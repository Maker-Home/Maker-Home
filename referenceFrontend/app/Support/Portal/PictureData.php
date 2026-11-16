<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\FileAnswer;

/**
 * A person's photo as a page draws it (docs/design.md MEM-13, DIR-1, SEC-19): written into the page as a
 * `data:` address, which the page's policy allows for a picture, so the browser asks nothing more and the
 * photo is never served at an address of its own. Only the four types of picture the server takes are
 * drawn, named by the type the server read from the bytes; anything else is not drawn.
 */
final class PictureData
{
    /**
     * The types of picture drawn, by the media type the API answers.
     *
     * @var list<string>
     */
    public const array PICTURES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * The picture as a `data:` address; null where the answer is no picture of a type drawn.
     *
     * @param  FileAnswer  $file  The file the API answered.
     */
    public static function of(FileAnswer $file): ?string
    {
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));
        if (! in_array($type, self::PICTURES, true) || $file->bytes === '') {
            return null;
        }

        return 'data:'.$type.';base64,'.base64_encode($file->bytes);
    }
}
