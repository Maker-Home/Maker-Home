<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * `PUT /admin/people/{personId}/agreementSignatures/{agreementSignatureId}/scan`: attach the scan of an
 * agreement signed on paper (docs/design.md AGR-7, setSignatureScan). Its bytes go to the API as they
 * came, which reads their type from them and refuses a file it does not take, or a second scan, in its
 * own words; the frontend keeps nothing of it. A refusal goes back to the form's own page; a scan kept
 * goes to the person's page.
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
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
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
        $scan = $file instanceof UploadedFile && $file->isValid() ? $file->getContent() : '';
        if ($scan === '') {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Some of what you entered is not right.', [RecordPaperSignature::FILE_FIELD => 'Choose the scan of the paper.']), self::FORM);

            return new RedirectResponse($backTo, 303);
        }
        $kept = $this->api->setSignatureScan($agreementSignatureId, $scan);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'setSignatureScan', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.people.show', ['personId' => $personId]), 'The scan was attached.');
    }
}
