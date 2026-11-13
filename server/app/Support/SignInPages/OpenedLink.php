<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use Illuminate\Contracts\Session\Session;

/**
 * The link a browser has opened, kept in its session on the sign-in pages by the link's public id
 * (docs/design.md SEC-32): opening a link keeps it here and sends the browser on to a page whose address
 * carries no secret, and that page acts on it only when it is pressed. The secret itself is never kept.
 */
final readonly class OpenedLink
{
    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'signInPages.openedLink';

    /**
     * Keep a link as the one the browser opened, in place of any before.
     *
     * @param  Session  $session  The browser's session.
     * @param  string  $linkId  The link's public id.
     */
    public static function keep(Session $session, string $linkId): void
    {
        $session->put(self::SESSION_KEY, $linkId);
    }

    /**
     * The public id of the link the browser opened, or null.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function of(Session $session): ?string
    {
        $kept = $session->get(self::SESSION_KEY);

        return is_string($kept) ? $kept : null;
    }

    /**
     * Forget the link the browser opened.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }
}
