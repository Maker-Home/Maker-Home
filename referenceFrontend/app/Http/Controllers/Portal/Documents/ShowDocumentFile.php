<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Middleware\MarkCacheControl;
use App\Services\Portal\PortalResponses;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /portal/documents/{documentId}/files/{fileId}`: one file of a document the person may read
 * (docs/design.md POR-15, SEC-19, `readDocumentFile`), one call. Its bytes are given as the API gave them, as
 * an attachment that no shared cache keeps (`private`, kept by the person's browser, which asks again
 * before using it) and is never shown as a page: a picture keeps its type, so
 * the document's text can draw it, and any other file is given as bytes alone, which a browser only saves.
 * A file the person may not have is refused in the API's words.
 */
final readonly class ShowDocumentFile
{
    /** The type a file that is not a picture is given as. */
    public const string BYTES = 'application/octet-stream';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalResponses  $responses  The page when the API refuses.
     */
    public function __construct(
        private ApiClient $api,
        private PortalResponses $responses,
    ) {}

    /**
     * The file.
     *
     * @param  string  $documentId  The document.
     * @param  string  $fileId  The file.
     */
    public function __invoke(string $documentId, string $fileId): Response
    {
        $file = $this->api->readDocumentFile($documentId, $fileId);
        if ($file instanceof Refusal) {
            return $this->responses->refusedPage($file, 'readDocumentFile', ShowDocuments::TITLE);
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => in_array($type, PictureData::PICTURES, true) ? $type : self::BYTES,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => MarkCacheControl::PRIVATE,
        ]);
    }
}
