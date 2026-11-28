<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\Services\Admin\AdminFeedback;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/versions/new`: Publish version N of an agreement (docs/design.md AGR-1,
 * AGR-3, CNT-4, readDocument), an act's page ({@see DocumentForm::drawPublish()}) that the agreement's Publish
 * version leads to: its Type, Text or PDF, starting at the agreement's own, its title and its text as they
 * stand, whether everyone signs again and by which day, and the menu's tick. It carries the document's version
 * tag as this page read it ({@see RecordTags}), so a version someone else published meanwhile is refused and
 * not overwritten, and the idempotency key the version is published under. It opens for a person the
 * documents' screens open for and for one the document says may change it ({@see DocumentScreen::opened()}).
 * After Preview ({@see self::PREVIEWED}) it is drawn from what was typed, put back, with the text as members
 * will read it.
 * A document that is no agreement has no such page: its address leads to the document's page, where its text
 * is written. The list the document's page was opened from is kept.
 */
final readonly class ShowPublishDocumentVersion
{
    /** The page's title where it is refused. */
    public const string TITLE = 'Publish a version';

    /** The name of the answer Preview keeps for this page ({@see PublishDocumentVersion}). */
    public const string PREVIEWED = 'publishPreview';

    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person, and the document's read.
     * @param  DocumentForm  $form  The page.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  UrlGenerator  $urls  The document's page, for a document that is no agreement.
     * @param  AdminFeedback  $feedback  Whether Preview was pressed.
     */
    public function __construct(
        private DocumentScreen $screen,
        private DocumentForm $form,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left and the list's address.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response|RedirectResponse
    {
        $document = $this->screen->opened($documentId, self::TITLE);
        if ($document instanceof Response) {
            return $document;
        }
        $from = ShowDocument::fromList($request);
        if ($document->signing === null) {
            return new RedirectResponse($this->urls->route('admin.documents.show', ['documentId' => $documentId, ...$from]), 303);
        }

        // After Preview the page is drawn from what was typed, put back, with the text as members will read it.
        $previewed = $this->feedback->kept(self::PREVIEWED) !== null;
        $typed = $request->old();
        $input = $previewed && is_array($typed) ? DocumentInput::fromRequest(new Request(request: $typed)) : DocumentInput::fromDocument($document);

        return $this->form->drawPublish($document, $input, $previewed, $this->keys->forForm($request, DocumentForm::FORM), RecordTags::forForm($request, DocumentForm::FORM, $document->etag), $from);
    }
}
