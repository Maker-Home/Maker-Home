<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Document;
use App\ApiClient\DocumentVersionFile;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/versions/{versionNumber}`: one version of a document, read only
 * (docs/design.md CNT-4, AGR-1, AGR-3, readDocumentVersion): its title, who made it and when, the day by
 * which everyone must sign it again where it asks that, its text drawn as that version is drawn
 * ({@see VersionBody}), and the files it held, by name, type and size. A file whose bytes are still kept, as the
 * document holds it now, can be saved, and its picture is drawn; the bytes of one since replaced or
 * removed are not kept, which the version says, and the text shows its mark as typed. A link leads to
 * the version before. A version given as a PDF is drawn as its link ({@see VersionPdf}), whose words name
 * an agreement where the document is one now, which a second call, made for such a version alone, reads
 * (`readDocument`); where that read is refused, the link names a PDF alone.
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
        $document = $version->pdf === null ? null : $this->api->readDocument($documentId);
        $pdf = $version->pdf === null ? null : VersionPdf::of($version->documentId, $version->number, $version->title, $version->pdf, $document instanceof Document && $document->signing !== null);
        $kept = array_values(array_filter($version->files, static fn (DocumentVersionFile $file): bool => $file->bytesKept));

        return new Response($this->views->make('admin.documents.version', [
            'version' => $version,
            'text' => VersionBody::of($version->body, $version->bodyFormat, array_map(static fn (DocumentVersionFile $file): string => $file->id, $kept), $pdf),
            'files' => array_column(array_map(static fn (DocumentVersionFile $file): array => ['id' => $file->id, 'file' => $file], $kept), 'file', 'id'),
        ])->render());
    }
}
