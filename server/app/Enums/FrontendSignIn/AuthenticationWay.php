<?php

declare(strict_types=1);

namespace App\Enums\FrontendSignIn;

/**
 * A way a person may answer a second factor step or give a reauthentication on a first-party frontend (docs/design.md
 * SEC-2, SEC-59): what a step offers in `ways`, and the `way` an answer names. A person who has a second
 * factor is offered only the ways that are one.
 */
enum AuthenticationWay: string
{
    /** The person's password. */
    case Password = 'password';

    /** A link sent to the person's sign-in address, opened in the same browser and pressed. */
    case EmailedLink = 'emailedLink';

    /** A code from an authenticator app. */
    case AuthenticatorCode = 'authenticatorCode';

    /** One of the person's recovery codes, which works once. */
    case RecoveryCode = 'recoveryCode';

    /** A passkey or a security key made at the address the person is signing in at. */
    case PasskeyOrSecurityKey = 'passkeyOrSecurityKey';
}
