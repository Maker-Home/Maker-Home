<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\Document;
use App\ApiClient\DocumentVersion;
use App\ApiClient\DocumentVersionFile;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\Steps;
use App\Support\Portal\VersionBody;
use App\Support\Portal\VersionPdf;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/versions/{versionNumber}`: one version of a document, read only
 * (docs/design.md CNT-4, AGR-1, AGR-3, ADM-1, readDocumentVersion), under the record head: its title and
 * its number, who made it and when, the day by which everyone must sign it again where it asks that, its
 * text drawn as that version is drawn ({@see VersionBody}), and the files it held, by name, type and size.
 * A file whose bytes are still kept, as the document holds it now, can be saved, and its picture is drawn;
 * the bytes of one since replaced or removed are not kept, which the version says, and the text shows its
 * mark as typed. A version given as a PDF is drawn as its link ({@see VersionPdf}), whose words name an
 * agreement where the document is one now.
 *
 * The page steps through the document's versions by their numbers, with no read of neighbors: versions are
 * numbered from one and never removed, so the version before is the number less one and the version after
 * the number more one, up to the document's latest, which the document's read gives (`readDocument`, sent
 * in the same round as the version's). Back leads to the versions on the document's page, keeping the list
 * that page was opened from (`from`). Where the document's read is refused, the page has no Next and no
 * place, and a PDF's link names a PDF alone.
 */
final readonly class ShowDocumentVersion
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The version and its document, read together.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  UrlGenerator  $urls  The document's page and the versions beside this one.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminAnswers $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list the document's page was opened from.
     * @param  string  $documentId  The document's id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     */
    public function __invoke(Request $request, string $documentId, string $versionNumber): Response
    {
        $this->access->token();
        $versionAsked = $this->pool->readDocumentVersion($documentId, $versionNumber);
        $documentAsked = $this->pool->readDocument($documentId);
        $this->pool->send();
        $version = $versionAsked->answer();
        if ($version instanceof Refusal) {
            return $this->pages->refusedPage($version, 'readDocumentVersion', 'Version');
        }
        $document = $documentAsked->answer();
        $document = $document instanceof Document ? $document : null;
        $pdf = $version->pdf === null ? null : VersionPdf::of($version->documentId, $version->number, $version->title, $version->pdf, $document?->signing !== null);
        $kept = array_values(array_filter($version->files, static fn (DocumentVersionFile $file): bool => $file->bytesKept));

        return new Response($this->views->make('admin.documents.version', [
            'version' => $version,
            'steps' => $this->steps($version, $document?->version, ShowDocument::fromList($request)),
            'text' => VersionBody::of($version->body, $version->bodyFormat, array_map(static fn (DocumentVersionFile $file): string => $file->id, $kept), $pdf),
            'files' => array_column(array_map(static fn (DocumentVersionFile $file): array => ['id' => $file->id, 'file' => $file], $kept), 'file', 'id'),
        ])->render());
    }

    /**
     * The way to step through the document's versions from this one, by their numbers.
     *
     * @param  DocumentVersion  $version  The version.
     * @param  ?int  $latest  The number of the document's latest version; null where the document's read was refused.
     * @param  array<string, string>  $from  The list the document's page was opened from, as its address carries it.
     */
    private function steps(DocumentVersion $version, ?int $latest, array $from): Steps
    {
        $link = fn (int $number): string => $this->urls->route('admin.documents.version', ['documentId' => $version->documentId, 'versionNumber' => $number, ...$from]);
        $before = $version->number > 1 ? $version->number - 1 : null;
        $after = $latest !== null && $version->number < $latest ? $version->number + 1 : null;

        return new Steps(
            back: $this->urls->route('admin.documents.show', ['documentId' => $version->documentId, ...$from]).'#documentVersions',
            previous: $before === null ? null : $link($before),
            previousName: $before === null ? null : 'Version '.$before,
            next: $after === null ? null : $link($after),
            nextName: $after === null ? null : 'Version '.$after,
            place: $latest === null ? null : $version->number.' of '.$latest,
            inList: true,
            backTo: 'Versions',
        );
    }
}
