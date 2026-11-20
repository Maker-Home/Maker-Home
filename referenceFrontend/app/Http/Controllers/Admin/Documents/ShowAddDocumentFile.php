<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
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
 * the document's page opens in a modal.
 */
final readonly class ShowAddDocumentFile
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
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
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every document, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, 'Add a file');
        if ($unopened !== null) {
            return $unopened;
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->pages->refusedPage($document, 'readDocument', 'Add a file');
        }

        return new Response($this->views->make('admin.documents.addFile', ['document' => $document, 'etag' => RecordTags::forForm($request, AddDocumentFile::FORM, $document->etag)])->render());
    }
}
