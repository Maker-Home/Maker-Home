<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * Why the access check refused, as a fixed code (docs/design.md ACC-3): empty when it allowed. A reader
 * branches on whether it was allowed alone and shows the two lines of any reason, one it does not know
 * among them, since more reasons are added as more checks are built.
 */
enum AccessReason: string
{
    /** Nothing refused: the check allowed. */
    case None = '';

    /** The credential belongs to nobody: text that is no code, a code never made or no longer working, or a code of a person no longer on record. */
    case CredentialUnknown = 'credentialUnknown';

    /** The person is suspended. */
    case Suspended = 'suspended';

    /** No membership covers the person, or the one that did has ended. */
    case NoMembership = 'noMembership';

    /** The person's joining is not finished. */
    case MembershipPending = 'membershipPending';

    /** The membership is past its grace period. */
    case MembershipLapsed = 'membershipLapsed';

    /** The key that asked is in a demonstration, during which every check from it is refused, whoever's the credential is (R576). */
    case KeyInDemonstration = 'keyInDemonstration';

    /** The tool or area the hardware is located at is out of service; the second line is the reason given with the mark (ACC-12). */
    case OutOfService = 'outOfService';
}
