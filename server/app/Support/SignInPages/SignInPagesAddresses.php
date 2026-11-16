<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Support\SignIn\SignInPageAddresses;

/**
 * The paths of the server's sign-in pages (docs/design.md API-13, R37), and the full address of a link
 * the pages send, on the server's own address, which is set at install.
 *
 * A link's address carries its secret in its query string, never in its path (SEC-32, R191, LOG-3), so
 * nothing that records a path records a secret. The pages answer that address by keeping the link in the
 * browser's session and sending the browser on to a page whose address carries no secret.
 *
 * A sign-in or reset link asked through a first-party frontend lands on that frontend instead, at
 * {@see FRONTEND_LINK} on the origin of the frontend's own that its key's client registered (SEC-20,
 * R271): the same secret, in the same query field, at another address ({@see landedAt()}). Which origin
 * that is, is decided where the call is passed; here it is only joined to the path.
 */
final readonly class SignInPagesAddresses
{
    /** The sign-in page. */
    public const string SIGN_IN = '/signIn';

    /** Where the browser goes once signed in when nothing else waits for it. */
    public const string SECURITY = '/signIn/security';

    /** Where a link's secret arrives, in the query field {@see LINK_SECRET}. */
    public const string LINK = '/signIn/links';

    /** The query field a link's secret travels in. */
    public const string LINK_SECRET = 'secret';

    /** The page an emailed sign-in link opens. */
    public const string EMAILED_LINK = '/signIn/emailedLink';

    /** The page where a new password is chosen, from a set-up link or a reset link. */
    public const string NEW_PASSWORD = '/signIn/newPassword';

    /** The page that confirms a new sign-in address. */
    public const string CONFIRM_ADDRESS = '/signIn/confirmAddress';

    /** The page that says a new sign-in address is confirmed. */
    public const string ADDRESS_CONFIRMED = '/signIn/addressConfirmed';

    /** The page that confirms an address for messages. */
    public const string CONFIRM_MESSAGE_ADDRESS = '/signIn/confirmMessageAddress';

    /** The page that says an address for messages is confirmed. */
    public const string MESSAGE_ADDRESS_CONFIRMED = '/signIn/messageAddressConfirmed';

    /** The page every request for a link is answered with. */
    public const string LINK_SENT = '/signIn/linkSent';

    /** The page a security reauthentication's link opens. */
    public const string SECURITY_LINK = '/signIn/securityLink';

    /** The page an undo's link opens. */
    public const string UNDO_ADDRESS = '/signIn/undoAddress';

    /** The page that says the old sign-in address is back. */
    public const string ADDRESS_UNDONE = '/signIn/addressUndone';

    /** The page that asks for a reset link. */
    public const string RESET = '/signIn/reset';

    /** The page that signs out, and says so. */
    public const string SIGN_OUT = '/signIn/signOut';

    /** The page that says a link does not work. */
    public const string LINK_NOT_WORKING = '/signIn/linkNotWorking';

    /** Where a reauthentication is given, followed by the reauthentication's id: the address the sign-in part gives out. */
    public const string REAUTHENTICATION = SignInPageAddresses::REAUTHENTICATION_PATH;

    /** The page an emailed link for a reauthentication opens. */
    public const string REAUTHENTICATION_LINK = '/signIn/reauthenticationLink';

    /** The page a claim's link opens, where the sign-in is set up and nothing of the record is shown (MIG-4). */
    public const string CLAIM = '/signIn/claim';

    /** The page where a person whose claim's link cannot set up a sign-in gives an address of their own (W-72). */
    public const string CLAIM_ADDRESS = '/signIn/claimAddress';

    /** The page that says a claim's link was sent to the address given, if it can be. */
    public const string CLAIM_LINK_SENT = '/signIn/claimLinkSent';

    /** The page a claim ends on: the sign-in is set, and it links to the portal. */
    public const string CLAIMED = '/signIn/claimed';

    /** Where a sign-in or reset link asked through a first-party frontend lands, on that frontend's origin. */
    public const string FRONTEND_LINK = '/signIn/link';

    /** Where a reauthentication's link asked through a first-party frontend lands, on that frontend's origin. */
    public const string FRONTEND_REAUTHENTICATION_LINK = '/confirm/link';

    /**
     * @param  string  $serverAddress  The server's address, with its scheme.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The full address of a link, carrying its secret.
     *
     * @param  string  $secret  The link's secret.
     */
    public function link(#[\SensitiveParameter] string $secret): string
    {
        return rtrim($this->serverAddress, '/').self::LINK.'?'.http_build_query([self::LINK_SECRET => $secret]);
    }

    /**
     * Where a link lands on a first-party frontend: a path of the frontend's joined to its origin.
     *
     * @param  string  $origin  The frontend's origin, its scheme, host and any port, with no path.
     * @param  string  $path  {@see FRONTEND_LINK} or {@see FRONTEND_REAUTHENTICATION_LINK}.
     *
     * @throws \InvalidArgumentException When the origin is not one, or the path is neither.
     */
    public static function frontendLanding(string $origin, string $path): string
    {
        if (! in_array($path, [self::FRONTEND_LINK, self::FRONTEND_REAUTHENTICATION_LINK], true)) {
            throw new \InvalidArgumentException('A link lands on a frontend at one of the two paths it has for links.');
        }
        $parts = parse_url($origin);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['https', 'http'], true) || ($parts['host'] ?? '') === ''
            || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
            throw new \InvalidArgumentException('A frontend\'s origin is a scheme, a host and a port, with nothing after them.');
        }

        return $origin.$path;
    }

    /**
     * The same link, landing at another address: its secret, in the same query field, on a page that is
     * not one of the server's. A link whose landing is null is the server's own and is answered as it is.
     *
     * @param  string  $link  The link's address on the server, carrying its secret.
     * @param  ?string  $landsAt  Where it lands instead, as {@see frontendLanding()} gives it; null for the
     *                            server's pages.
     *
     * @throws \InvalidArgumentException When the link carries no secret, or the landing has a query or a
     *                                   fragment of its own.
     */
    public static function landedAt(#[\SensitiveParameter] string $link, ?string $landsAt): string
    {
        if ($landsAt === null) {
            return $link;
        }
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $secret = $query[self::LINK_SECRET] ?? null;
        if (! is_string($secret) || $secret === '') {
            throw new \InvalidArgumentException('A link carries its secret in its query.');
        }
        if (str_contains($landsAt, '?') || str_contains($landsAt, '#')) {
            throw new \InvalidArgumentException('Where a link lands has no query or fragment of its own.');
        }

        return $landsAt.'?'.http_build_query([self::LINK_SECRET => $secret]);
    }
}
