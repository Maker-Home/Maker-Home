<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use Illuminate\Contracts\Session\Session;

/**
 * The fingerprint a browser's presses of links are known by (docs/design.md SEC-20, R96): the SHA-256 of
 * the pages' session id the browser came with, never the id. It is kept in the browser's session too, so
 * a press made after the first one gave the browser a new session id (a sign-in does) is still known as
 * the same browser's, as is one made with the old id while the first was answered.
 */
final readonly class LinkPresses
{
    /** Where the fingerprint is kept in the browser's session. */
    private const string SESSION_KEY = 'signInPages.pressedAs';

    /**
     * The browser's fingerprint, kept in its session from the first time it is asked.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     */
    public static function fingerprintOf(Session $session): string
    {
        $kept = $session->get(self::SESSION_KEY);
        if (is_string($kept) && preg_match('/^[0-9a-f]{64}$/', $kept) === 1) {
            return $kept;
        }
        $fingerprint = hash('sha256', $session->getId());
        $session->put(self::SESSION_KEY, $fingerprint);

        return $fingerprint;
    }
}
