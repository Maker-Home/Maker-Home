<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/documents/{documentId}/audience`: Change's save, who can read a document set on it
 * (docs/design.md CNT-1, CNT-7, changeDocument), with the audience alone, which writes no version, and back
 * to its page, where the card Who can read it is redrawn. The document is read first (readDocument). Where
 * its audience is no longer the one the form was drawn from, which the form carries, someone changed it
 * meanwhile: nothing is sent, and the form is drawn again, choosing who can read it as it now stands, with
 * a line that says so, so a stale form never undoes another's change. An audience the same as the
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
     * @param  Request  $request  The form, with the audience and the plan, role or certification it names.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.documents.audience', ['documentId' => $documentId]);
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->outcome->refused($request, $document, 'readDocument', DocumentForm::AUDIENCE_FORM, $backTo);
        }
        if (! DocumentInput::drawnFromAudienceOf($request, $document)) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::DocumentChangedSince->value, 'Someone changed who can read this since you opened it. Check it and save again.'), DocumentForm::AUDIENCE_FORM);

            return new RedirectResponse($backTo, 303);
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
        $changed = $this->api->changeDocument($documentId, $change);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDocument', DocumentForm::AUDIENCE_FORM, $backTo);
        }

        return $this->outcome->done($request, $shown, 'Who can read it was changed.');
    }
}
