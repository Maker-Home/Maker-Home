<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /portal/pages/{pageId}/files/{pageFileId}`: one file of a page the person may read
 * (docs/design.md POR-15, SEC-19, `readDocumentFile`), one call. Its bytes are given as the API gave them, as
 * an attachment that is not kept along the way and is never shown as a page: a picture keeps its type, so
 * the page's text can draw it, and any other file is given as bytes alone, which a browser only saves.
 * A file the person may not have is refused in the API's words.
 */
final readonly class ShowPageFile
{
    /** The type a file that is not a picture is given as. */
    public const string BYTES = 'application/octet-stream';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
    ) {}

    /**
     * The file.
     *
     * @param  string  $pageId  The page.
     * @param  string  $pageFileId  The file.
     */
    public function __invoke(string $pageId, string $pageFileId): Response
    {
        $file = $this->api->readDocumentFile($pageId, $pageFileId);
        if ($file instanceof Refusal) {
            return $this->answers->refusedPage($file, 'readDocumentFile', ShowPages::TITLE);
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => in_array($type, PictureData::PICTURES, true) ? $type : self::BYTES,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
