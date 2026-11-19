<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/documents/{documentId}`: Edit's save, a document's title and text published as its next
 * version (docs/design.md CNT-1, CNT-4, CNT-7, publishDocumentVersion), and back to its page. The document
 * is read first (readDocument), so that a title and a text that are the document's as it stands send
 * nothing. The version goes with the version the form was drawn from and the idempotency key the form
 * carries, so a version someone else published meanwhile is refused in the API's words and nothing is
 * overwritten, and a second press publishes no second version. A form that says no version it was drawn
 * from is not sent: it goes back to the form, refused and drawn from the document as it stands, since
 * sending it against the current version could overwrite one its writer never saw. Who can read it and whether it is in the
 * menu are not on this form: each is changed on its own card ({@see ChangeDocumentAudience},
 * {@see ChangeDocumentMenu}). Sent with Preview, nothing is changed: the form is drawn again with what was
 * typed and the text shown as members will see it, the document's files among it. A refusal goes back to
 * the form in the API's words, with what was typed put back.
 */
final readonly class ChangeDocument
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  DocumentForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The document's page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A form with no version, refused here.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form, with the title, the text, the version it was drawn from and the idempotency key.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response|RedirectResponse
    {
        $backTo = $this->urls->route('admin.documents.edit', ['documentId' => $documentId]);
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->outcome->refused($request, $document, 'readDocument', DocumentForm::FORM, $backTo);
        }
        $input = DocumentInput::fromRequest($request);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $fromVersion = FormInput::wholeNumberOf(FormInput::text($request, DocumentInput::FROM_VERSION));
        if ($fromVersion === null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'This form is out of date. Open Edit again and save your change from there.'), DocumentForm::FORM);

            return new RedirectResponse($backTo, 303);
        }
        if (DocumentInput::previewing($request)) {
            return $this->form->draw($document, $input, true, $key, $fromVersion);
        }
        $shown = $this->urls->route('admin.documents.show', ['documentId' => $documentId]);
        $version = $input->toVersion($document, $fromVersion);
        if ($version === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        $published = $this->api->publishDocumentVersion($documentId, $version, $key);
        if ($published instanceof Refusal) {
            return $this->outcome->refused($request, $published, 'publishDocumentVersion', DocumentForm::FORM, $backTo);
        }

        return $this->outcome->done($request, $shown, 'The document was saved as version '.$published->version.'.');
    }
}
