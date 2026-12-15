<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pictures;

use App\ApiClient\FileAnswer;
use App\Services\Links\LinkApi;
use App\Support\Kit\PictureUrl;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /programs|items/{id}/pictures/{pictureId}`: a program's or an item's picture as anyone may see it, and
 * an approved picture of a review of a program's sessions, at the API's own path under the frontend's address
 * (docs/design.md SEC-62, EVT-38, EVT-1, SVC-1, `readProgramPicture`, `readItemPicture`,
 * `readProgramReviewPicture`). It is the address the server hands to each place
 * a session is posted, and the one a visitor's pages and the Open Graph tags draw, so it is fetched by outside
 * places and by people who are not signed in. It serves nobody in particular: its route stands outside the web
 * group's steps (routes/web/publicPictures.php), so it starts and reads no session and no sign-in, sets no
 * cookie, and its one call carries the frontend's key and no person's token, whoever's browser asks
 * ({@see LinkApi::client()} given no token). So it gives only what the public may see, and answers a signed-in
 * admin exactly as a visitor: a draft's, a private session's, a session's for members, a retired program's, an old
 * id and an id that names nothing are all not found alike; a signed-in person's pages draw through the proxy
 * of pictures by their own credentials (App\Http\Controllers\Photos\ShowPhoto).
 *
 * Its bytes are given as the API gave them, with the type the server read from them, as an attachment, with
 * the header that stops a browser guessing another type; only a picture of a type a page draws is passed on.
 * A picture's bytes never change under its id. Every picture of an item is public, offered or not, so a
 * browser and the front alike keep it a year. A program's picture can stop being public, so it is
 * kept a year by the browser alone, and once it is replaced, removed or made private the next request of
 * anyone whose browser does not hold it reaches the server, which answers it not found. A refusal and any
 * other type are not found, with nothing in the answer and nothing kept.
 */
final readonly class ShowPublicPicture
{
    /** How a picture of an item is kept: a year, by the browser and the front alike, never asked again. */
    public const string KEPT_PUBLIC = 'public, max-age=31536000, immutable';

    /** How a program's picture, or a session review's, is kept: a year, by the browser alone, never asked again. */
    public const string KEPT_PRIVATE = 'private, max-age=31536000, immutable';

    /** How a picture not found is kept: never. */
    public const string NOT_KEPT = 'no-store';

    /** The first word of the path of an item's picture, which is always public. */
    private const string ITEMS = 'items/';

    /**
     * @param  LinkApi  $api  The API, called with no person's token.
     */
    public function __construct(private LinkApi $api) {}

    /**
     * The picture.
     *
     * @param  string  $path  The API's path of its read, under `/api/v1/` ({@see PictureUrl::PUBLIC_PATTERN}).
     */
    public function __invoke(string $path): Response
    {
        $file = preg_match('#\A'.PictureUrl::PUBLIC_PATTERN.'\z#', $path) === 1 ? PictureUrl::read($this->api->client(null), $path) : null;
        $type = $file instanceof FileAnswer ? PictureData::typeOf($file) : null;
        if (! $file instanceof FileAnswer || $type === null) {
            return new Response('', 404, ['Cache-Control' => self::NOT_KEPT, 'X-Content-Type-Options' => 'nosniff']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => str_starts_with($path, self::ITEMS) ? self::KEPT_PUBLIC : self::KEPT_PRIVATE,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
