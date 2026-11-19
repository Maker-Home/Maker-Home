<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/{pageId}/files/{pageFileId}`: one file of any page, as it stands (docs/design.md
 * CNT-3, SEC-19, readDocumentFile), one call. Its bytes are given as the API gave them, as an
 * attachment that is not kept along the way and is never shown as a page: a picture keeps its type, so
 * the page's text can draw it, and any other file is given as bytes alone, which a browser only saves.
 */
final readonly class ShowPageFile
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
     * @param  string  $pageId  The page's id, from the path.
     * @param  string  $pageFileId  The file's id, from the path.
     */
    public function __invoke(string $pageId, string $pageFileId): Response
    {
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every page, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, 'File');
        if ($unopened !== null) {
            return $unopened;
        }
        $file = $this->api->readDocumentFile($pageId, $pageFileId);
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
