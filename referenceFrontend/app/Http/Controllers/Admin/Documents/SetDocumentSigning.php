<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetDocumentSigningRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/documents/{documentId}/signing`: the save of Require signing and Change signing
 * (docs/design.md CNT-7, AGR-1, AGR-3, MEM-4, setDocumentSigning): whether the document holds a membership
 * until it is signed, from the tick, how many days a signature counts, from the question whether
 * signatures expire ({@see AgreementInput}), with the document's version tag the form was drawn with
 * ({@see RecordTags}), and back to the document's page, whose cards it redraws, since an agreement's cards say and
 * offer what a document's do not ({@see ShowDocument::SIGNING}), with the notice that it must be signed.
 * Signing writes no version and so takes no idempotency key: the same terms sent twice change nothing
 * more. A yes to the question with no whole number is answered here on its field and nothing is sent; any
 * refusal of the API, that the document cannot be signed or is deleted among them, goes back to the form
 * in the API's words, with what was chosen put back.
 */
final readonly class SetDocumentSigning
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'documentSigning';

    /** The tick that holds a membership until the document is signed, `1` where it is ticked. */
    public const string HOLDS = 'holdsMemberships';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The document's page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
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
     * @param  Request  $request  The form, with the tick, the question whether signatures expire and the tag it was drawn with.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.documents.signing', ['documentId' => $documentId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setDocumentSigning', self::FORM, $backTo);
        }
        $lifetime = AgreementInput::lifetime($request);
        if ($lifetime instanceof ShownRefusal) {
            $this->feedback->refused($lifetime, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $set = $this->api->setDocumentSigning($documentId, new SetDocumentSigningRequest(FormInput::text($request, self::HOLDS) === '1', $lifetime), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setDocumentSigning', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.documents.show', ['documentId' => $documentId]), $set->title.' must be signed.');
    }
}
