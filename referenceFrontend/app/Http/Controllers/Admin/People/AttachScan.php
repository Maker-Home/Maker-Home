<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/people/{personId}/agreementSignatures/{agreementSignatureId}/scan`: attach the scan of an
 * agreement signed on paper (docs/design.md AGR-7, setSignatureScan). Its bytes go to the API as they
 * came, which reads their type from them and refuses a file it does not take, or a second scan, in its
 * own words; the frontend keeps nothing of it. It goes with the signature's version tag the form was
 * drawn with ({@see RecordTags}). A refusal goes back to the form's own page; a scan kept goes to the
 * person's page.
 */
final readonly class AttachScan
{
    /** The form's name on its page. */
    public const string FORM = 'attachScan';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     * @param  AdminFeedback  $feedback  The refusal for the form's page.
     * @param  FileUploads  $uploads  The scan, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the scan.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $agreementSignatureId  The signature's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $agreementSignatureId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.signatureScan.create', ['personId' => $personId, 'agreementSignatureId' => $agreementSignatureId]);
        $file = $request->files->get(RecordPaperSignature::FILE_FIELD);
        $request->files->remove(RecordPaperSignature::FILE_FIELD);
        $scan = $this->uploads->read($file, 'Choose the scan of the paper.');
        if ($scan->fault !== null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', [RecordPaperSignature::FILE_FIELD => $scan->fault]), self::FORM);

            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setSignatureScan', self::FORM, $backTo);
        }
        $kept = $this->api->setSignatureScan($agreementSignatureId, $scan->bytes, $etag);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'setSignatureScan', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.people.show', ['personId' => $personId]), 'The scan was attached.');
    }
}
