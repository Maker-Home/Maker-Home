<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/files/new`: the form that adds a file to a document (docs/design.md
 * CNT-3, CNT-4, readDocument): the file, and the name it is put at, which is the file's own name where none
 * is given. The document's files are listed, since a file added at a name the document already has
 * replaces that file and keeps its place in the text, so the form carries the document's version tag
 * ({@see RecordTags}), which the API asks where the name is one the document has. A form's own page, which
 * the document's page opens in a modal. It opens for a person whose role reads every document, and for one
 * the document says may change it ({@see DocumentScreen::openedToWriters()}).
 */
final readonly class ShowAddDocumentFile
{
    /**
     * @param  DocumentScreen  $screen  Whether the form opens for the person, and the document's read.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private DocumentScreen $screen,
        private Factory $views,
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
        $document = $this->screen->openedToWriters($documentId, 'Add a file');
        if ($document instanceof Response) {
            return $document;
        }

        return new Response($this->views->make('admin.documents.addFile', ['document' => $document, 'etag' => RecordTags::forForm($request, AddDocumentFile::FORM, $document->etag)])->render());
    }
}
