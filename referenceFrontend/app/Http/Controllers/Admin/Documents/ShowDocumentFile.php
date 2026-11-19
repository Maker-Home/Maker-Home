<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/files/{fileId}`: one file of any document, as it stands
 * (docs/design.md CNT-3, SEC-19, readDocumentFile), one call. Its bytes are given as the API gave them, as
 * an attachment that is not kept along the way and is never shown as a page: a picture keeps its type, so
 * the document's text can draw it, and any other file is given as bytes alone, which a browser only saves.
 */
final readonly class ShowDocumentFile
{
    /** The type a file that is not a picture is given as. */
    public const string BYTES = 'application/octet-stream';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
    ) {}

    /**
     * The file.
     *
     * @param  string  $documentId  The document's id, from the path.
     * @param  string  $fileId  The file's id, from the path.
     */
    public function __invoke(string $documentId, string $fileId): Response
    {
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every document, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, 'File');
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
