<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/edit`: Edit, the form that publishes a document's title and text as its
 * next version (docs/design.md CNT-1, CNT-7, readDocument), starting from the document as it stands, with
 * its files listed, each with the mark that puts it in the text ({@see DocumentForm}). It asks nothing
 * else. It carries the version it was drawn from, so a version someone else published meanwhile is refused
 * and not overwritten, and the idempotency key the new version is published under, so a second press
 * publishes no second version. Drawn again after its own refusal, it keeps the version the text was
 * written against, as the form sent it, with what was typed put back: so after "someone saved this
 * document since" a second press is refused again, and the writer opens the current version and Edit
 * again to write against it.
 */
final readonly class ShowEditDocument
{
    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person.
     * @param  ApiClient  $api  The API.
     * @param  DocumentForm  $form  The form.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     */
    public function __construct(
        private DocumentScreen $screen,
        private ApiClient $api,
        private DocumentForm $form,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response
    {
        // The reads answer anyone what they may read, so the screen opens only for a role that reads every document or manages agreements, live now.
        $unopened = $this->screen->unopened('Edit the document');
        if ($unopened !== null) {
            return $unopened;
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->pages->refusedPage($document, 'readDocument', 'Edit the document');
        }

        $kept = FormFaults::fromSession($request->session())->form === DocumentForm::FORM ? $request->old(DocumentInput::FROM_VERSION) : null;
        $fromVersion = (is_string($kept) ? FormInput::wholeNumberOf($kept) : null) ?? $document->version;

        return $this->form->draw($document, DocumentInput::fromDocument($document), false, $this->keys->forForm($request, DocumentForm::FORM), $fromVersion);
    }
}
