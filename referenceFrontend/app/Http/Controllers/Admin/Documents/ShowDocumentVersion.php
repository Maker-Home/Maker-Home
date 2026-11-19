<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentVersionFile;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Portal\DocumentMarks;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/versions/{versionNumber}`: one version of a document, read only
 * (docs/design.md CNT-4, readDocumentVersion): its title, who made it and when, its text drawn as members
 * saw it, and the files it held, by name, type and size. A file whose bytes are still kept, as the
 * document holds it now, can be saved, and its picture is drawn; the bytes of one since replaced or
 * removed are not kept, which the version says, and the text shows its mark as typed. A link leads to
 * the version before.
 */
final readonly class ShowDocumentVersion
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
     * @param  string  $documentId  The document's id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     */
    public function __invoke(string $documentId, string $versionNumber): Response
    {
        $version = $this->api->readDocumentVersion($documentId, $versionNumber);
        if ($version instanceof Refusal) {
            return $this->pages->refusedPage($version, 'readDocumentVersion', 'Version');
        }
        $kept = array_values(array_filter($version->files, static fn (DocumentVersionFile $file): bool => $file->bytesKept));

        return new Response($this->views->make('admin.documents.version', [
            'version' => $version,
            'blocks' => DocumentMarks::blocks($version->body, array_map(static fn (DocumentVersionFile $file): string => $file->id, $kept)),
            'files' => array_column(array_map(static fn (DocumentVersionFile $file): array => ['id' => $file->id, 'file' => $file], $kept), 'file', 'id'),
        ])->render());
    }
}
