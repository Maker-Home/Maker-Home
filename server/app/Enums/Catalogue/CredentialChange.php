<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * What an operation closed to delegated credentials changes (docs/design.md PRM-14, API-10, API-18): the
 * catalogue `x-catalogues.credentialChanges`. A personal token and a key alone do everything their person
 * or their permissions allow, but for an operation that declares one of these: it changes how the
 * credential's own person signs in, or makes a credential that would outlast revoking the one that made it,
 * a temporary password for another person among them.
 */
enum CredentialChange: string
{
    /** It changes the person's own password, or sets another person's temporary password, which its answer carries (SEC-69). */
    case Password = 'password';

    /** It changes the email address the person signs in with. */
    case SignInAddress = 'signInAddress';

    /** It sets up, removes or replaces one of the person's second factors, recovery codes included. */
    case SecondFactor = 'secondFactor';

    /** It makes a personal token or an integration key. */
    case TokenOrKey = 'tokenOrKey';
}
