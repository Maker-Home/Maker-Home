<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Events\ShowEventPicture as ShowManagedEventPicture;
use App\Http\Controllers\Public\Events\ShowEventPicture;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * An event's picture as its two addresses pass it on (docs/design.md EVT-42; {@see ShowEventPicture},
 * {@see ShowManagedEventPicture}): the bytes as the API gave them, with the type the server read from
 * them, as an attachment, with the header that stops a browser guessing another type. Only a picture of a
 * type a page draws is passed on. A picture's bytes never change under its id, so the browser keeps it
 * for a year and never asks again; it is kept by the browser alone (`private`) and by no shared cache
 * along the way, so once a picture is replaced, removed or made private the next request of anyone
 * whose browser does not hold it reaches the server, which answers it not found. The admin's address
 * stands in the web group, whose first step marks everything served to a signed-in person not to be kept
 * (App\Http\Middleware\MarkNoStore, SEC-62), so there it is kept by nothing. A refusal and any other
 * type are not found, with nothing in the answer and nothing kept.
 */
final readonly class EventPictureFile
{
    /** How long a browser keeps a picture: a year, and never asked again, by the browser alone. */
    public const string KEPT = 'private, max-age=31536000, immutable';

    /** How a picture not found is kept: never. */
    public const string NOT_KEPT = 'no-store';

    /**
     * The answer of an address of the picture.
     *
     * @param  FileAnswer|Refusal  $file  What the API answered.
     */
    public static function answer(FileAnswer|Refusal $file): Response
    {
        $type = $file instanceof FileAnswer ? PictureData::typeOf($file) : null;
        if (! $file instanceof FileAnswer || $type === null) {
            return new Response('', 404, ['Cache-Control' => self::NOT_KEPT, 'X-Content-Type-Options' => 'nosniff']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => self::KEPT,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
