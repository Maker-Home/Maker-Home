<?php

declare(strict_types=1);

namespace App\Http\Controllers\Photos;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\Support\Kit\PictureAddress;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /photos/{path}`: a picture the API gives as the URL of its read (docs/design.md MEM-13, EVT-1, SVC-1,
 * SEC-62, `photoUrl` and `picture`), passed on with the caller's own credentials, as the signed-in person
 * where there is one and as a visitor otherwise, so the server alone decides who is given it. Its path is the
 * API's path, one of the picture reads alone ({@see PictureAddress::PATTERN}), so nothing else is ever passed
 * on; its query (`v`) is the version the API gave a person's photo, which changes with the picture, and an
 * event's, a course's or an item's picture is a new path each time it changes. Its bytes are given with the
 * type the server read from them, inline, with the header that stops a browser guessing another type. A
 * person's given photo, an instructor's, the photo of who is in the building and an event's, a course's or an
 * item's picture are at an address that changes with the picture, so the person's own browser keeps each for
 * a year and never asks again, the admin area's pages included, and no shared cache keeps it (docs/design.md
 * SEC-62, App\Http\Middleware\MarkCacheControl). A roster's photo, which may be the private photo, is kept
 * by no one, wherever it is drawn. A refusal, and any file that is no picture a page draws, are not found,
 * with nothing in the answer and nothing kept.
 */
final readonly class ShowPhoto
{
    /** How the picture is kept: by the person's own browser alone, for a year, never asked again. */
    public const string KEPT = 'private, max-age=31536000, immutable';

    /** The path of a roster's photo, which may be the private photo, so is kept by no one. */
    private const string ROSTER = 'eventRegistrations/';

    /** How a picture not found is kept: never. */
    public const string NOT_KEPT = 'no-store';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The picture.
     *
     * @param  string  $path  The API's path of its read, under `/api/v1/`.
     */
    public function __invoke(string $path): Response
    {
        $file = PictureAddress::read($this->api, $path);
        $type = $file instanceof FileAnswer ? PictureData::typeOf($file) : null;
        if (! $file instanceof FileAnswer || $type === null) {
            return new Response('', 404, ['Cache-Control' => self::NOT_KEPT, 'X-Content-Type-Options' => 'nosniff']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline',
            'Cache-Control' => self::keptAs($path),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * How a picture is kept: a year by the person's own browser at an address that changes with it; a roster's
     * photo by no one.
     *
     * @param  string  $path  The API's path of its read.
     */
    private static function keptAs(string $path): string
    {
        return str_starts_with($path, self::ROSTER) ? self::NOT_KEPT : self::KEPT;
    }
}
