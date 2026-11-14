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

    /** The page a security proof's link opens. */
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

    /** Where a fresh proof is given, followed by the proof's id: the address the sign-in part gives out. */
    public const string FRESH_PROOF = SignInPageAddresses::FRESH_PROOF_PATH;

    /** The page an emailed link for a fresh proof opens. */
    public const string FRESH_PROOF_LINK = '/signIn/freshProofLink';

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
}
