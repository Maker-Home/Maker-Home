<?php

declare(strict_types=1);

namespace App\Enums\FrontendSignIn;

/**
 * Where a sign-in stands after a step a first-party frontend passed on (docs/design.md API-13, SEC-2):
 * the `state` of the one answer of a sign-in step. It says which page the frontend draws next.
 */
enum FrontendSignInState: string
{
    /** The browser is signed in. The frontend asks for the one-time code and exchanges it. */
    case SignedIn = 'signedIn';

    /** The first factor was right and the person has a second factor, which the frontend now asks for. */
    case SecondFactorNeeded = 'secondFactorNeeded';

    /** The person's second factor was given for a reset link, and the frontend now asks for the new password. */
    case NewPasswordNeeded = 'newPasswordNeeded';
}
