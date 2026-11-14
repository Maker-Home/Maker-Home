<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

/**
 * The paths of the second factor's pages (docs/design.md API-13, SEC-2, SEC-59): the step after the
 * first factor, for a sign-in, a fresh proof, a set-up or reset link and a change on the security page,
 * and the page on the
 * security pages where a person sets up and removes their second factors.
 */
final readonly class SecondFactorPagesAddresses
{
    /** The step of a sign-in in progress. */
    public const string SIGN_IN_STEP = '/signIn/secondFactor';

    /** The step of a fresh proof, followed by the proof's id. */
    public const string PROOF_STEP = '/signIn/secondFactor/proof/';

    /** The step before a set-up or reset link sets a password. */
    public const string LINK_STEP = '/signIn/secondFactor/link';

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
}
