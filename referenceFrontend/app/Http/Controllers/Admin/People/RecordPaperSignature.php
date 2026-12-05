<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\RecordPaperSignatureRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/paperSignatures`: record an agreement the person signed on paper, then
 * attach its scan (docs/design.md AGR-2, AGR-7, AGR-8, recordPaperSignature, setSignatureScan). The form
 * names the agreement, the version on the paper, the day it was signed, and the name written on it; for a
 * person under 18 (the form says so with the field `minor`) the paper's two parts, the member's own name
 * and a parent or guardian's, the guardian on record chosen or one not on record, either part left out
 * where it is empty, so the answer lists one signature or two, and the scan is put on each, with the
 * version tag that answer gave the signature, so nothing is read again; the scan's bytes go to the API as they
 * came, which reads their type from them. A form without a scan, or with a version that is not a whole number, is sent back before
 * anything is recorded. The signature is sent with the idempotency key the form's page drew, so a second
 * press records no second signature (API-4). The form's page and the person's page it leads to keep the list
 * the person's page was opened from ({@see ChangeCourse::listOf()}).
 *
 * A signature recorded stands, whatever happens to its scan: it is never changed or removed. So a scan
 * the API refuses after the signature was recorded sends the browser to the person's page, whose
 * Agreements card says the signature was recorded and its scan was not, in the API's words, and offers
 * to attach the scan there. A refusal of the signature itself goes back to the form, with what was typed put back; a file
 * cannot be.
 */
final readonly class RecordPaperSignature
{
    /** The form's name on its page. */
    public const string FORM = 'paperSignature';

    /** The name of the person page's Agreements card, where a refused scan is shown. */
    public const string CARD = 'agreements';

    /** The field of the scan. */
    public const string FILE_FIELD = 'scan';

    /** The reader's sentence where no scan was chosen, which marks the form sent without one. */
    private const string NO_SCAN = 'No scan was chosen.';

    /** The fields typed, which come back after a refusal. */
    private const array TYPED = ['documentId', 'versionNumber', 'signedOn', 'nameAsSigned', 'guardianPersonId', 'guardianNameAsSigned', 'minor', IdempotencyKeys::FIELD];

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FileUploads  $uploads  The scan, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the scan.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $fromList = OpenedFrom::keptOrSent($request);
        $backTo = $this->urls->route('admin.people.paperSignatures.create', ['personId' => $personId, ...$fromList]);
        $file = $request->files->get(self::FILE_FIELD);
        $request->files->remove(self::FILE_FIELD);
        // The scan is optional (AGR-7): no file chosen is no fault, a file that did not arrive is.
        $scan = $this->uploads->read($file, self::NO_SCAN);
        $withScan = $scan->fault !== self::NO_SCAN;
        $version = FormInput::wholeNumber($request, 'versionNumber', 'Some of what you entered is not right.');
        if (($withScan && $scan->fault !== null) || ! is_int($version)) {
            return $this->back($request, new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', array_filter([
                'versionNumber' => is_int($version) ? null : 'Give the number of the version on the paper.',
                self::FILE_FIELD => $scan->fault,
            ], static fn (?string $fault): bool => $fault !== null)), $backTo);
        }
        $minor = FormInput::text($request, 'minor') === '1';
        $guardianName = FormInput::filled($request, 'guardianNameAsSigned');
        $name = FormInput::filled($request, 'nameAsSigned');
        // A minor's paper has two parts, either of which may be left empty; an adult's, the one name.
        $signatures = $this->api->recordPaperSignature($personId, new RecordPaperSignatureRequest(
            FormInput::text($request, 'documentId'),
            $version,
            FormInput::text($request, 'signedOn'),
            nameAsSigned: $minor && $name === null ? Omitted::Field : (string) $name,
            guardianNameAsSigned: $minor && $guardianName !== null ? $guardianName : Omitted::Field,
            guardianPersonId: $minor ? (FormInput::filled($request, 'guardianPersonId') ?? Omitted::Field) : Omitted::Field,
        ), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($signatures instanceof Refusal) {
            return $this->outcome->refused($request, $signatures, 'recordPaperSignature', self::FORM, $backTo);
        }
        $person = $this->urls->route('admin.people.show', ['personId' => $personId, ...$fromList]);
        if (! $withScan) {
            return $this->outcome->done($request, $person, 'The paper signature was recorded.');
        }
        foreach ($signatures->items as $signature) {
            $kept = $this->api->setSignatureScan($signature->id, $scan->bytes, $signature->etag);
            if ($kept instanceof Refusal) {
                return $this->outcome->refusedShown($request, $this->refusals->forPerson($kept, 'setSignatureScan'), self::CARD, $person, []);
            }
        }

        return $this->outcome->done($request, $person, 'The paper signature was recorded with its scan.');
    }

    /**
     * Back to the form, with the refusal beside it and what was typed put back.
     *
     * @param  Request  $request  The form's request.
     * @param  ShownRefusal  $refusal  What is wrong.
     * @param  string  $backTo  The form's page.
     */
    private function back(Request $request, ShownRefusal $refusal, string $backTo): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $refusal, self::FORM, $backTo, $request->only(self::TYPED));
    }
}
