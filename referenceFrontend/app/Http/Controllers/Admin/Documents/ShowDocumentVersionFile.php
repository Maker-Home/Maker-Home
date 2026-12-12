<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/versions/{versionNumber}/files/{fileId}`: a file as one version of a document
 * held it (docs/design.md CNT-4, SEC-19, SEC-62, readDocumentVersionFile), one call, whatever the document holds
 * now. Its bytes are given as the API gave them, as an attachment that is not kept along the way and is never
 * shown as a page: a picture keeps its type, so the version's text can draw it, and any other file is given as
 * bytes alone, which a browser only saves. It is given as the document's own files are
 * ({@see ShowDocumentFile}): to a person whose role reads every document, and to one the document says may change
 * it ({@see DocumentScreen::unopenedFile()}).
 */
final readonly class ShowDocumentVersionFile
{
    /**
     * @param  DocumentScreen  $screen  Whether the file is given to the person.
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $pages  The page when the API refuses.
     */
    public function __construct(
        private DocumentScreen $screen,
        private ApiClient $api,
        private AdminResponses $pages,
    ) {}

    /**
     * The file.
     *
     * @param  string  $documentId  The document's id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     * @param  string  $fileId  The file's id, from the path.
     */
    public function __invoke(string $documentId, string $versionNumber, string $fileId): Response
    {
        $unopened = $this->screen->unopenedFile($documentId, 'File');
        if ($unopened !== null) {
            return $unopened;
        }
        $file = $this->api->readDocumentVersionFile($documentId, $versionNumber, $fileId);
        if ($file instanceof Refusal) {
            return $this->pages->refusedPage($file, 'readDocumentVersionFile', 'File');
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => in_array($type, PictureData::PICTURES, true) ? $type : ShowDocumentFile::BYTES,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
