<?php

declare(strict_types=1);

namespace App\Enums\Claims;

/**
 * Where a person the move brought stands in claiming their record (docs/design.md MIG-4, W-72), derived
 * from their invitations, their links and whether they sign in here, and never stored.
 */
enum ClaimState: string
{
    /** The person signs in here: the record is claimed, or a sign-in was given by hand. */
    case Claimed = 'claimed';

    /** A link was sent, and it still works. */
    case Invited = 'invited';

    /** An invitation is waiting to be sent. */
    case Sending = 'sending';

    /** A link was sent, and it has run out or was used up without a claim. */
    case LinkRanOut = 'linkRanOut';

    /** Nobody has invited the person yet, and nothing holds an invitation back. */
    case NotInvited = 'notInvited';

    /** No invitation can go to the person now; the reason says why, and they claim at the door. */
    case HeldBack = 'heldBack';
}
