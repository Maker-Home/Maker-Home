<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Store;

use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Documents\ShowDocumentFile;
use App\Services\Links\LinkApi;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /store/pictures/{itemId}/{itemPictureId}`: one picture of an item, as anyone may see it
 * (docs/design.md SVC-1, POR-20, SEC-62, `readItemPicture`). It serves nobody in particular: its route
 * stands outside the web group's steps (routes/web/storePictures.php), so it starts and reads no session
 * and no sign-in, and its one call carries the frontend's key and no person's token, whoever's browser
 * asks ({@see LinkApi::client()} given no token). So it answers a signed-in member exactly as a visitor,
 * the picture is public, and it may be kept for a year by the browser and the front alike: a picture's
 * bytes never change under its id. Its bytes are given as the API gave them, with the type the server
 * read from them, as a page's file is ({@see ShowDocumentFile}); only a picture of a type a page draws is
 * passed on. Every picture of an item is public, offered or not, so this is the one address of a picture,
 * the admin's Store's included. A refusal and any other type are not found, for everyone, with nothing in
 * the answer and nothing kept.
 */
final readonly class ShowItemPicture
{
    /** How long a browser or the front may keep a picture: a year, and never asked again. */
    public const string KEPT = 'public, max-age=31536000, immutable';

    /**
     * @param  LinkApi  $api  The API, called with no person's token.
     */
    public function __construct(private LinkApi $api) {}

    /**
     * The picture.
     *
     * @param  string  $itemId  The item.
     * @param  string  $itemPictureId  One of its pictures.
     */
    public function __invoke(string $itemId, string $itemPictureId): Response
    {
        $file = $this->api->client(null)->readItemPicture($itemId, $itemPictureId);
        $type = $file instanceof FileAnswer ? self::pictureType($file) : null;
        if ($file instanceof Refusal || $type === null) {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => self::KEPT,
        ]);
    }

    /**
     * The type of picture the file is, as the server read it from its bytes; null where it is no picture
     * a page draws, or holds nothing.
     *
     * @param  FileAnswer  $file  The file the API answered.
     */
    private static function pictureType(FileAnswer $file): ?string
    {
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return in_array($type, PictureData::PICTURES, true) && $file->bytes !== '' ? $type : null;
    }
}
