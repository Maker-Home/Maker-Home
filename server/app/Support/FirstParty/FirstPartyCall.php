<?php

declare(strict_types=1);

namespace App\Support\FirstParty;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * The names a call of a first-party frontend is read by (docs/design.md API-13, API-16, API-17, SEC-54),
 * the one place they are written: the three headers a marked key states, the request attributes the
 * first-party step keeps what it read under, and the mark a browser's session carries of the key it was
 * opened through. A part that stands on the step reads these by name.
 *
 * The device a browser says it is, kept under {@see DEVICE_ATTRIBUTE}, is a string of at most
 * {@see DEVICE_LENGTH} characters, kept only where the frontend stated one; it is shown to the person
 * as text and used for nothing else. The frontend's address, kept under {@see ORIGIN_ATTRIBUTE}, is
 * the origin as text in canonical form ({@see FrontendOrigin::text()}): its scheme and host in lower
 * case, and its port only where it is not the scheme's default. The fingerprint kept under {@see PRESSED_AS_ATTRIBUTE} is the
 * SHA-256, in hexadecimal, of a handle that was stated and was not one the server gave through this key,
 * taken before the session was replaced, so that a second press with an old handle is found by it.
 */
final class FirstPartyCall
{
    /** The header the handle of the browser's session is stated in, and answered in. */
    public const string HANDLE_HEADER = 'MH-Browser-Session';

    /**
     * The form of a handle, as the contract describes it and as the step takes one: exactly 40 letters
     * and digits, the form of an id of the session manager, which is what an answer gives. A regular
     * expression without delimiters, in the dialect the contract's patterns are written in.
     */
    public const string HANDLE_PATTERN = '^[A-Za-z0-9]{40}$';

    /** The header the browser's own words about what it is are stated in. */
    public const string DEVICE_HEADER = 'MH-Caller-Device';

    /** The header the frontend's own address is stated in. */
    public const string ORIGIN_HEADER = 'MH-Frontend-Origin';

    /** The request attribute the browser's words about itself are kept under, a string. */
    public const string DEVICE_ATTRIBUTE = 'mh.callerDevice';

    /** The request attribute the frontend's address is kept under: its origin as text, scheme, host and port. */
    public const string ORIGIN_ATTRIBUTE = 'mh.firstPartyOrigin';

    /** The request attribute the fingerprint of a handle that was replaced is kept under. */
    public const string PRESSED_AS_ATTRIBUTE = 'mh.pressedAs';

    /** The session key that holds the public id of the key a browser's session was opened through. */
    public const string OPENED_THROUGH = 'mh.openedThroughKey';

    /** The longest device text kept. */
    public const int DEVICE_LENGTH = 200;

    /**
     * Whether a stated value has the form of a handle ({@see HANDLE_PATTERN}).
     *
     * @param  ?string  $stated  What the header held; null where it held nothing.
     */
    public static function isHandle(?string $stated): bool
    {
        return $stated !== null && preg_match('/'.self::HANDLE_PATTERN.'/D', $stated) === 1;
    }

    /**
     * Whether a session was opened through a frontend's key, as against one born at the server's pages.
     *
     * @param  Session  $session  A started session.
     */
    public static function openedThroughAKey(Session $session): bool
    {
        return is_string($session->get(self::OPENED_THROUGH));
    }

    /**
     * Whether a request came through the first-party step: it is the step that keeps the frontend's
     * address on it.
     *
     * @param  Request  $request  The request.
     */
    public static function isFirstParty(Request $request): bool
    {
        return is_string($request->attributes->get(self::ORIGIN_ATTRIBUTE));
    }
}
