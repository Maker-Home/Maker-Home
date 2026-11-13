<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

/**
 * A way a person proves who they are in a sign-in session (docs/design.md API-15, SEC-2): the
 * contract's `factorProof.factor`. An authenticator code and a passkey or security key are second factors.
 * A development sign-in is neither: it is the record that the sample admin of a developer's machine
 * signed in with the sample password, which there makes a role's powers live with no second factor
 * (OPS-37, D192), so a session never says a second factor was proven when none was.
 */
enum SignInFactor: string
{
    /** The person's password. */
    case Password = 'password';

    /** An emailed sign-in link, opened and pressed. */
    case EmailedLink = 'emailedLink';

    /** A code from an authenticator app. */
    case AuthenticatorCode = 'authenticatorCode';

    /** A passkey or a security key. */
    case PasskeyOrSecurityKey = 'passkeyOrSecurityKey';

    /** The sample admin's sign-in on a developer's machine, with the sample password (OPS-37). */
    case DevelopmentSignIn = 'developmentSignIn';

    /**
     * The session's column that holds when this factor was last proven.
     */
    public function column(): string
    {
        return match ($this) {
            self::Password => 'password_proven_at',
            self::EmailedLink => 'emailed_link_proven_at',
            self::AuthenticatorCode => 'authenticator_code_proven_at',
            self::PasskeyOrSecurityKey => 'passkey_proven_at',
            self::DevelopmentSignIn => 'development_sign_in_proven_at',
        };
    }

    /**
     * Whether this is a second factor, which a role's powers need (SEC-2, SEC-21).
     */
    public function isSecondFactor(): bool
    {
        return match ($this) {
            self::AuthenticatorCode, self::PasskeyOrSecurityKey => true,
            self::Password, self::EmailedLink, self::DevelopmentSignIn => false,
        };
    }
}
