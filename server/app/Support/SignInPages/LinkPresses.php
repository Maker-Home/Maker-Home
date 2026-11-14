<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * The fingerprint a browser's presses of links are known by (docs/design.md SEC-20, R96): the SHA-256 of
 * the pages' session id a press came with, never the id. Each press that uses a link records the
 * fingerprint of the id it came with, and keeps it in the browser's session in place of any before. So a
 * second press is known as the same browser's whether it comes with the session id the first press gave
 * (a sign-in gives a new one, and carries the kept fingerprint over) or with the id the first came with,
 * whose session the first press may have ended: that one hashes to the fingerprint recorded.
 *
 * A browser that calls through a first-party frontend names its session by a handle, and a handle the
 * store no longer holds is never adopted: a new session is started in its place. The step that does so
 * keeps the SHA-256 of the handle as it was stated on the request ({@see PRESSED_AS}), and a press takes
 * it from there ({@see takeStated()}), so a second press that comes with the handle the first came with
 * is still known as that browser's. On the server's pages nothing is kept there and nothing changes.
 */
final readonly class LinkPresses
{
    /** Where the fingerprint of the last press is kept in the browser's session. */
    private const string SESSION_KEY = 'signInPages.pressedAs';

    /**
     * The request attribute that holds the SHA-256 of the handle a call through a first-party frontend
     * stated, where the store held no session of it and a new one was started: a string of 64 hex digits,
     * set by the step that passes such a call.
     */
    public const string PRESSED_AS = 'mh.pressedAs';

    /**
     * The fingerprint a press that uses a link records: that of the session id it came with, kept in the
     * browser's session in place of any before.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     */
    public static function pressedAs(Session $session): string
    {
        $fingerprint = hash('sha256', $session->getId());
        $session->put(self::SESSION_KEY, $fingerprint);

        return $fingerprint;
    }

    /**
     * Keep the fingerprint a press of this browser was found by, so its later presses are known by it
     * too, whatever session id they come with.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     * @param  string  $fingerprint  The fingerprint the press was found by.
     */
    public static function keep(Session $session, string $fingerprint): void
    {
        $session->put(self::SESSION_KEY, $fingerprint);
    }

    /**
     * The fingerprints a press of this browser is known by: the one its last press kept, and that of the
     * session id this request came with.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     * @return list<string>
     */
    public static function knownAs(Session $session): array
    {
        $current = hash('sha256', $session->getId());
        $kept = $session->get(self::SESSION_KEY);

        return is_string($kept) && preg_match('/^[0-9a-f]{64}$/', $kept) === 1 && $kept !== $current ? [$kept, $current] : [$current];
    }

    /**
     * Keep in the browser's session the fingerprint of the handle a call stated, where a new session was
     * started in place of the one it named ({@see PRESSED_AS}), so a press it makes is known by it as well
     * as by the new session's id. A request with none, as every request of the server's pages is, changes
     * nothing.
     *
     * @param  Request  $request  The request, with the browser's session.
     */
    public static function takeStated(Request $request): void
    {
        $stated = $request->attributes->get(self::PRESSED_AS);
        if (is_string($stated) && preg_match('/^[0-9a-f]{64}$/', $stated) === 1) {
            self::keep($request->session(), $stated);
        }
    }
}
