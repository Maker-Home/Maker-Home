<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/documents/{documentId}/audience`: Change's save, who can read a document set on it
 * (docs/design.md CNT-1, CNT-7, changeDocument), with the audience alone, which writes no version, and back
 * to its page, whose cards are redrawn. The document is read first (readDocument). The change goes with
 * the document's version tag the form was drawn with ({@see RecordTags}), so a change over another's made
 * meanwhile is refused in the API's words and never undoes it. An audience the same as the
 * document's is not sent again, even where it names a role since retired. A plan, a role or a
 * certification chosen with none named is not sent. A refusal goes back to the form in the API's words,
 * with what was chosen put back.
 */
final readonly class ChangeDocumentAudience
{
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
     * @param  Request  $request  The form, with the audience, the plan, role or certification it names, and the tag it was drawn with.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.documents.audience', ['documentId' => $documentId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeDocument', DocumentForm::AUDIENCE_FORM, $backTo);
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->outcome->refused($request, $document, 'readDocument', DocumentForm::AUDIENCE_FORM, $backTo);
        }
        $shown = $this->urls->route('admin.documents.show', ['documentId' => $documentId]);
        $change = DocumentInput::fromRequest($request)->toAudience($document);
        if ($change instanceof ShownRefusal) {
            $this->feedback->refused($change, DocumentForm::AUDIENCE_FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        if ($change === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        $changed = $this->api->changeDocument($documentId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDocument', DocumentForm::AUDIENCE_FORM, $backTo);
        }

        return $this->outcome->done($request, $shown, 'Who can read it was changed.');
    }
}
