<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/versions`: every version of a document, the first first, a page of the
 * API's list at a time (docs/design.md CNT-4, listDocumentVersions), deleted documents' versions included.
 * Each row is a link to the version, read only, with its title, how many files it held, who made it and
 * when. The document's title heads the list, from the document as it stands (readDocument). It is the
 * Versions tab of the document's page, under its head with Edit, Add file and Delete, as its Overview
 * draws them ({@see ShowDocument}). It opens for a person the documents' screens open for, and for one the
 * document says may change it ({@see DocumentScreen::opened()}).
 */
final readonly class ListDocumentVersions
{
    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person, whether they may delete it, and where its head leads back to.
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private DocumentScreen $screen,
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response
    {
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every document or manages agreements, live now, or for a person the document says may change it.
        $document = $this->screen->opened($documentId, 'Versions');
        if ($document instanceof Response) {
            return $document;
        }
        $cursor = FormInput::query($request, 'cursor');
        $versions = $this->api->listDocumentVersions($documentId, $cursor);
        if ($versions instanceof Refusal) {
            return $this->pages->refusedPage($versions, 'listDocumentVersions', 'Versions');
        }

        return new Response($this->views->make('admin.documents.versions', [
            'document' => $document,
            'versions' => $versions,
            'cursor' => $cursor,
            'managesIt' => $this->screen->managesIt($document),
            'back' => $this->screen->backTo($document),
        ])->render());
    }
}
