<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\DocumentFile;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/documents/{documentId}`: one document the person may read (docs/design.md POR-15, CNT-7,
 * SEC-19, `readDocument`), one call: its title, its text drawn as its version is drawn, by its `bodyFormat`
 * ({@see VersionBody}), into markup of the frontend's own, never as markup the writer typed, so a script
 * typed into a document shows as text, and
 * its files, each a link that saves it. A picture the text names is drawn from the frontend's own address
 * for the file, one more call each as the browser fetches it. A document the person is not among those it
 * is for is refused in the API's words, which name who it is for.
 */
final readonly class ShowDocument
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $documentId  The document.
     */
    public function __invoke(string $documentId): Response
    {
        $this->access->token();
        $document = $this->pool->readDocument($documentId)->answer();
        if ($document instanceof Refusal) {
            return $this->responses->refusedPage($document, 'readDocument', ShowDocuments::TITLE);
        }

        return new Response($this->views->make('portal.documents.show', [
            'document' => $document,
            'text' => VersionBody::of($document->body ?? '', $document->bodyFormat, array_map(static fn (DocumentFile $file): string => $file->id, $document->files ?? [])),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $document->files ?? []), 'file', 'id'),
        ])->render());
    }
}
