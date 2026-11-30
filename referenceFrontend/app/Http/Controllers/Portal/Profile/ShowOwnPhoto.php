<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\FileAnswer;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/photo`: the signed-in person's own picture, the photo they gave or their Gravatar,
 * which the account mark in the header draws (docs/design.md MEM-13, `readPersonPhoto`). It names no
 * person in its address: it is always the picture of the person the session stands for, so nobody can
 * ask for another's. Its query (`v`, {@see CurrentPerson::photoVersion()}) changes with the picture, so a
 * new one is asked for at once. Its bytes are given with the type the server read from them, inline,
 * with the header that stops a browser guessing another type. Its address changes with the picture, so
 * the person's own browser keeps it for a year and never asks again, and no shared cache keeps it
 * (`private`, App\Http\Middleware\MarkCacheControl, SEC-62). A refusal, and any file that is no picture a
 * page draws, are not found, with nothing in the answer and nothing kept.
 */
final readonly class ShowOwnPhoto
{
    /** The query that tells one picture from another. */
    public const string VERSION = 'v';

    /** How the picture is kept: by the person's own browser alone, for a year, never asked again. */
    public const string KEPT = 'private, max-age=31536000, immutable';

    /** How a picture not found is kept: never. */
    public const string NOT_KEPT = 'no-store';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whose picture it is: the signed-in person.
     */
    public function __construct(private ApiClient $api, private CurrentPerson $person) {}

    /**
     * The picture.
     */
    public function __invoke(): Response
    {
        $token = $this->person->token();
        $file = $token instanceof CurrentToken && $token->hasPhoto ? $this->api->readPersonPhoto($token->person->id) : null;
        $type = $file instanceof FileAnswer ? PictureData::typeOf($file) : null;
        if (! $file instanceof FileAnswer || $type === null) {
            return new Response('', 404, ['Cache-Control' => self::NOT_KEPT, 'X-Content-Type-Options' => 'nosniff']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline',
            'Cache-Control' => self::KEPT,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
