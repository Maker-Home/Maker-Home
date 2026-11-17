<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}/pictures/{itemPictureId}`: one picture of an item, as the admin signed in sees
 * it (docs/design.md SVC-1, SEC-62, `readItemPicture`), for the card Pictures and the admin's list: an item
 * not offered has pictures only an admin may read, so this is read with the admin's own token and never
 * kept along the way, as every admin page is not. Its bytes are given as the API gave them, with the type
 * the server read from them; only a picture of a type a page draws is passed on. A refusal, or any other
 * type, is not found, with nothing in the answer.
 */
final readonly class ShowItemPicture
{
    /**
     * @param  ApiClient  $api  The API, as the admin.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The picture.
     *
     * @param  string  $itemId  The item.
     * @param  string  $itemPictureId  One of its pictures.
     */
    public function __invoke(string $itemId, string $itemPictureId): Response
    {
        $file = $this->api->readItemPicture($itemId, $itemPictureId);
        $type = $file instanceof FileAnswer ? self::pictureType($file) : null;
        if ($file instanceof Refusal || $type === null) {
            return new Response('', 404, ['Cache-Control' => 'no-store, private']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => 'no-store, private',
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
