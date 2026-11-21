<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/edit`: Edit, the form that publishes a document's title and text as its
 * next version (docs/design.md CNT-1, CNT-7, readDocument), starting from the document as it stands, with
 * its files listed, each with the mark that puts it in the text ({@see DocumentForm}). It asks first the
 * Type, Text or PDF, starting at the document's own; an agreement's next version may be given as a PDF
 * in place of the text (AGR-1). It asks nothing else. It carries the document's version tag as this view read it ({@see RecordTags}), so a version
 * someone else published meanwhile is refused and not overwritten, and the idempotency key the new version
 * is published under, so a second press publishes no second version. Drawn again after its own refusal, it
 * holds what was typed, put back, and the tag of the document as it now stands: after "someone changed
 * this since you opened it" the writer opens the current version, from the link the form draws, and the
 * next press is made knowing of it. It opens for a person the screens open for, and for one the document
 * says may change it, such as the steward of the certifications that carry it ({@see DocumentScreen::opened()}).
 */
final readonly class ShowEditDocument
{
    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person, and the document's read.
     * @param  DocumentForm  $form  The form.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     */
    public function __construct(
        private DocumentScreen $screen,
        private DocumentForm $form,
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
        // The reads answer anyone what they may read, so the screen opens only for a role that reads every document or manages agreements, live now, or for a person the document says may change it.
        $document = $this->screen->opened($documentId, 'Edit the document');
        if ($document instanceof Response) {
            return $document;
        }

        return $this->form->draw($document, DocumentInput::fromDocument($document), false, $this->keys->forForm($request, DocumentForm::FORM), RecordTags::forForm($request, DocumentForm::FORM, $document->etag));
    }
}
