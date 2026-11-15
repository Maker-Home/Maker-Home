<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use Illuminate\Contracts\Session\Session;

/**
 * The link a browser has opened, kept in its session on the sign-in pages by the link's public id
 * (docs/design.md SEC-32): opening a link keeps it here and sends the browser on to a page whose address
 * carries no secret, and that page acts on it only when it is pressed. The secret itself is never kept.
 *
 * An opening through a first-party frontend is kept with an id of its own, which the frontend's page
 * carries to its press, so a press names the link the page showed: a link opened after the page was
 * drawn, in another tab or by another site sending the browser to its own link, replaces the opening and
 * its id, and a press naming the one before is refused (S-13).
 */
final readonly class OpenedLink
{
    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'signInPages.openedLink';

    /** Where the id of the opening is kept in the browser's session, beside the link. */
    private const string OPENING_KEY = 'signInPages.openedLinkOpening';

    /**
     * Keep a link as the one the browser opened, in place of any before, with the id of this opening.
     *
     * @param  Session  $session  The browser's session.
     * @param  string  $linkId  The link's public id.
     * @param  ?string  $openingId  The id of this opening, which a press names; null for an opening no
     *                              press names, and then none is kept.
     */
    public static function keep(Session $session, string $linkId, ?string $openingId = null): void
    {
        $session->put(self::SESSION_KEY, $linkId);
        if ($openingId === null) {
            $session->forget(self::OPENING_KEY);
        } else {
            $session->put(self::OPENING_KEY, $openingId);
        }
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
     * The id of the opening of the link the browser opened, or null where none was kept with it.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function openingOf(Session $session): ?string
    {
        $kept = $session->get(self::OPENING_KEY);

        return is_string($kept) ? $kept : null;
    }

    /**
     * Forget the link the browser opened, and its opening.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function forget(Session $session): void
    {
        $session->forget([self::SESSION_KEY, self::OPENING_KEY]);
    }
}
