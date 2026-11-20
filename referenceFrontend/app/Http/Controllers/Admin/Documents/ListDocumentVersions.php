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
 * draws them ({@see ShowDocument}).
 */
final readonly class ListDocumentVersions
{
    /**
     * @param  DocumentScreen  $screen  Whether the screen opens for the person.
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
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every document or manages agreements, live now.
        $unopened = $this->screen->unopened('Versions');
        if ($unopened !== null) {
            return $unopened;
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->pages->refusedPage($document, 'readDocument', 'Versions');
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
        ])->render());
    }
}
