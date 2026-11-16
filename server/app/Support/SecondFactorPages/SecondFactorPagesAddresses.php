<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

/**
 * The paths of the second factor's pages (docs/design.md API-13, SEC-2, SEC-59): the step after the
 * first factor, for a sign-in, a reauthentication, a set-up or reset link and a change on the security page,
 * and the page on the
 * security pages where a person sets up and removes their second factors.
 */
final readonly class SecondFactorPagesAddresses
{
    /** The step of a sign-in in progress. */
    public const string SIGN_IN_STEP = '/signIn/secondFactor';

    /** The step of a reauthentication, followed by the reauthentication's id. */
    public const string REAUTHENTICATION_STEP = '/signIn/secondFactor/reauthentication/';

    /** The step before a set-up or reset link sets a password. */
    public const string LINK_STEP = '/signIn/secondFactor/link';

    /** The step where a signed-in person gives their second factor again, when a role's powers lapsed. */
    public const string AGAIN = '/signIn/secondFactor/again';

    /** The step before a change on the security page. */
    public const string CHANGE_STEP = '/signIn/secondFactor/change';

    /** The page of a person's second factors. */
    public const string FACTORS = '/signIn/security/secondFactor';

    /** The page that sets up an authenticator app. */
    public const string AUTHENTICATOR = '/signIn/security/secondFactor/authenticator';

    /** The page that registers a passkey or security key. */
    public const string PASSKEY = '/signIn/security/secondFactor/passkey';

    /** The page that shows new recovery codes, once. */
    public const string RECOVERY_CODES = '/signIn/security/secondFactor/recoveryCodes';

    /** The script that talks to the browser's passkeys, the one script of the sign-in pages. */
    public const string PASSKEY_SCRIPT = '/assets/signIn/passkey.js';

    /** Where a sign-in in progress is dropped, to start again. */
    public const string START_AGAIN = '/signIn/secondFactor/startAgain';

    /**
     * The passkey script's address as the pages load it, carrying the file's modification time, so a
     * browser fetches it again once it has changed, as the layout does for each stylesheet.
     */
    public static function passkeyScript(): string
    {
        return self::PASSKEY_SCRIPT.'?v='.(int) filemtime(dirname(__DIR__, 3).'/public'.self::PASSKEY_SCRIPT);
    }
}
