<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Pages\ShowPageFile;
use App\Http\Middleware\MarkNoStore;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /store/pictures/{itemId}/{itemPictureId}`: one picture of an item (docs/design.md SVC-1, POR-20,
 * `readItemPicture`), one call, made as the caller this browser is, so a visitor is given only the pictures
 * of an item anyone may see. Its bytes are given as the API gave them, with the type the server read from
 * them, as a page's file is ({@see ShowPageFile}): only a picture of a
 * type a page draws is passed on, and anything else is not found. Since a picture's bytes never change
 * under its id, it may be kept for a year and is never asked again; to a signed-in person the shell's
 * {@see MarkNoStore} says it must not be stored instead (SEC-62). Every refusal of the
 * API, an item the caller may not see among them, is not found, with nothing in the answer.
 */
final readonly class ShowItemPicture
{
    /** How long a browser or the front may keep a picture: a year, and never asked again. */
    public const string KEPT = 'public, max-age=31536000, immutable';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The picture.
     *
     * @param  string  $itemId  The item.
     * @param  string  $itemPictureId  One of its pictures.
     *
     * @throws NotFoundHttpException Where the API refuses, or answers with no picture a page draws.
     */
    public function __invoke(string $itemId, string $itemPictureId): Response
    {
        $file = $this->api->readItemPicture($itemId, $itemPictureId);
        if ($file instanceof Refusal) {
            throw new NotFoundHttpException;
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));
        if (! in_array($type, PictureData::PICTURES, true) || $file->bytes === '') {
            throw new NotFoundHttpException;
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => self::KEPT,
        ]);
    }
}
