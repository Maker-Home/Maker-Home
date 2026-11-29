<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The stop of a quiet read that can no longer read (docs/design.md SEC-21): a part of a page reading
 * itself again while it waits for one thing to settle (App\Http\Middleware\StartBrowserSession::isQuietRead())
 * whose token has run out, whose sign-in has ended, or whose call the API refused for a second factor or
 * a reauthentication. Such a read starts nothing (no renewal of the token, no second factor's dialog, no
 * silent sign-in, no sign-in page): it is answered {@see answer()}, and public/assets/parts.js loads the
 * page whole, which asks what the read could not.
 *
 * The stop is kept on the request, so every later call the request would make is answered without being
 * sent (App\Services\Api\HttpApiTransport) and the answer is the stop whatever the page made of its
 * calls (App\Http\Middleware\AnswerStoppedRead).
 */
final class QuietReadStop
{
    /** The header of the answer that says the read stopped. */
    public const string HEADER = 'MH-Read-Stopped';

    /** The request's attribute the stop is kept under. */
    private const string ATTRIBUTE = 'mh.quietReadStopped';

    /**
     * Note that the request's read stopped.
     *
     * @param  Request  $request  The quiet read.
     */
    public static function note(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    /**
     * Whether the request's read stopped.
     *
     * @param  Request  $request  The request.
     */
    public static function isNoted(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true;
    }

    /**
     * The answer of a read that stopped: no content, the header that says so, and not to be stored.
     */
    public static function answer(): Response
    {
        return new Response('', Response::HTTP_NO_CONTENT, [self::HEADER => '1', 'Cache-Control' => 'no-store']);
    }
}
