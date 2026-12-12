<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/files/{fileId}`: one file of any document, as it stands
 * (docs/design.md CNT-3, SEC-19, readDocumentFile), one call. Its bytes are given as the API gave them, as
 * an attachment that is not kept along the way and is never shown as a page: a picture keeps its type, so
 * the document's text can draw it, and any other file is given as bytes alone, which a browser only saves.
 * It is given to a person whose role reads every document, and to one the document says may change it
 * ({@see DocumentScreen::unopenedFile()}).
 */
final readonly class ShowDocumentFile
{
    /** The type a file that is not a picture is given as. */
    public const string BYTES = 'application/octet-stream';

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
     * @param  string  $fileId  The file's id, from the path.
     */
    public function __invoke(string $documentId, string $fileId): Response
    {
        // The reads answer anyone what they may read, so the file is given only to a role that reads every document, live now, or to a person the document says may change it.
        $unopened = $this->screen->unopenedFile($documentId, 'File');
        if ($unopened !== null) {
            return $unopened;
        }
        $file = $this->api->readDocumentFile($documentId, $fileId);
        if ($file instanceof Refusal) {
            return $this->pages->refusedPage($file, 'readDocumentFile', 'File');
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => in_array($type, PictureData::PICTURES, true) ? $type : self::BYTES,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
