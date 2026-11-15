<?php

declare(strict_types=1);

namespace App\Enums\Claims;

/**
 * Why no invitation to claim a record goes to a person (docs/design.md MIG-4, W-72): an admin gives such
 * a person a sign-in at the door, after checking a photo ID (MEM-21, W-110).
 */
enum ClaimHeldBack: string
{
    /** No email address is on file for the person. */
    case NoAddressOnFile = 'noAddressOnFile';

    /** The person has not been seen for longer than the setting allows, so the address may be someone else's now. */
    case NotSeenRecently = 'notSeenRecently';

    /** The person signs in here by now, so there is nothing to claim. */
    case SignsInAlready = 'signsInAlready';

    /** The person may not sign in now: suspended, or merged into another record. */
    case MayNotSignIn = 'mayNotSignIn';
}
