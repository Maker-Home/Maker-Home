<?php

declare(strict_types=1);

namespace App\Enums\SecondFactor;

use App\Enums\SignIn\SignInFactor;

/**
 * A way a person proves their second factor (docs/design.md SEC-2, D117): a code from an authenticator
 * app, a passkey or security key, or a recovery code given when a factor was set up.
 */
enum SecondFactorKind: string
{
    /** A code from an authenticator app. */
    case AuthenticatorCode = 'authenticatorCode';

    /** A passkey or a security key. */
    case PasskeyOrSecurityKey = 'passkeyOrSecurityKey';

    /** A recovery code, good once. */
    case RecoveryCode = 'recoveryCode';

    /**
     * The factor a sign-in session records when this kind is proven. A recovery code stands in for the
     * authenticator app it is the fallback of: the session's factors name no recovery code of their own.
     */
    public function signInFactor(): SignInFactor
    {
        return match ($this) {
            self::AuthenticatorCode, self::RecoveryCode => SignInFactor::AuthenticatorCode,
            self::PasskeyOrSecurityKey => SignInFactor::PasskeyOrSecurityKey,
        };
    }
}
