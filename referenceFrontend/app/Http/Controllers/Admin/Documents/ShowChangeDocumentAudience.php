<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\Support\Admin\RecordTags;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/audience`: the form that changes who can read a document
 * (docs/design.md CNT-1, CNT-7, readDocument), starting from its audience as it stands, with the plans,
 * roles and certifications to choose from ({@see DocumentForm::drawAudience()}). It asks nothing else: the
 * text is published from Edit, and whether it is in the menu is changed on its own card. It carries the
 * document's version tag as this view read it ({@see RecordTags}). A form's own page,
 * which the document's page opens in a modal. It opens for a person whose role reads every document, and
 * for one the document says may change it, such as the steward of the certifications that carry it
 * ({@see DocumentScreen::openedToWriters()}). The choice of the people registered for a class of its
 * course says, where no course carries it yet, that nobody reads it until one does.
 */
final readonly class ShowChangeDocumentAudience
{
    /** The page's title. */
    public const string TITLE = 'Who can read it';

    /**
     * @param  DocumentScreen  $screen  Whether the form opens for the person, and the document's read.
     * @param  DocumentForm  $form  The form.
     */
    public function __construct(
        private DocumentScreen $screen,
        private DocumentForm $form,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response
    {
        // The reads answer anyone what they may read, so the screen opens only for a role that reads every document, live now, or for a person the document says may change it.
        $document = $this->screen->openedToWriters($documentId, self::TITLE);
        if ($document instanceof Response) {
            return $document;
        }

        return $this->form->drawAudience($document, DocumentInput::fromDocument($document), RecordTags::forForm($request, DocumentForm::AUDIENCE_FORM, $document->etag));
    }
}
