<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\FileAnswer;
use App\Http\Controllers\Portal\Profile\ShowOwnPhoto;
use App\Http\Controllers\Public\Events\ShowInstructorPhoto;

/**
 * A person's photo as a page draws it (docs/design.md MEM-13, DIR-1, SEC-19): written into the page as a
 * `data:` address, which the page's policy allows for a picture, so the browser asks nothing more and a
 * photo the page reads is never served at an address of its own. The photos a page draws without
 * reading them, an instructor's on a class's page and the signed-in person's own in the header's account
 * mark, are passed on at their own addresses ({@see ShowInstructorPhoto}, {@see ShowOwnPhoto}). Only the four types of picture the
 * server takes are drawn, named by the type the server read from the bytes; anything else is not drawn.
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
        $type = self::typeOf($file);

        return $type === null ? null : 'data:'.$type.';base64,'.base64_encode($file->bytes);
    }

    /**
     * The type of picture the file is, as the server read it from its bytes; null where it is no picture
     * of a type drawn, or holds nothing.
     *
     * @param  FileAnswer  $file  The file the API answered.
     */
    public static function typeOf(FileAnswer $file): ?string
    {
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return in_array($type, self::PICTURES, true) && $file->bytes !== '' ? $type : null;
    }
}
