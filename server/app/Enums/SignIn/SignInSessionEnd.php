<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

/**
 * Why a sign-in session ended (docs/design.md SEC-21, API-14, API-15, API-18, SEC-29), as its record
 * keeps it. Running out by itself (idle, greatest age, a personal token's end) is derived when asked and
 * never written.
 */
enum SignInSessionEnd: string
{
    /** The token in use was revoked, and the session with it, by its own holder. */
    case SignedOut = 'signedOut';

    /** The person ended this one session from elsewhere. */
    case EndedByPerson = 'endedByPerson';

    /** Someone other than the person ended this session, or signed them out everywhere: an admin, through the person's page (SEC-21, API-18). */
    case EndedByAdmin = 'endedByAdmin';

    /** The person signed out everywhere. */
    case SignedOutEverywhere = 'signedOutEverywhere';

    /** The member revoked a personal token. */
    case Revoked = 'revoked';

    /** A one-time code of this session was presented a second time (API-14). */
    case CodeReused = 'codeReused';

    /** An old renewal value of this session was presented again (API-15). */
    case RenewalReused = 'renewalReused';

    /** The person's password changed, in another session or from a reset link (SEC-21). */
    case PasswordChanged = 'passwordChanged';

    /** The person's sign-in address changed (SEC-21). */
    case SignInAddressChanged = 'signInAddressChanged';

    /** The person's second factor was reset (SEC-61, SEC-21). */
    case SecondFactorReset = 'secondFactorReset';

    /** The person was suspended (MEM-10, SEC-21). */
    case Suspended = 'suspended';

    /** The sign-in it belonged to was not the one kept when two records were merged (MEM-14). */
    case MergedAway = 'mergedAway';

    /** Everyone was signed out from the server (SEC-29, D177). */
    case EveryoneSignedOut = 'everyoneSignedOut';
}
