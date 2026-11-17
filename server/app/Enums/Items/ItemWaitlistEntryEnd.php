<?php

declare(strict_types=1);

namespace App\Enums\Items;

/**
 * How an entry on the waitlist of an extra item ended (docs/design.md SVC-10), kept once when it ends.
 */
enum ItemWaitlistEntryEnd: string
{
    /** Its person took the item. */
    case Accepted = 'accepted';

    /** Its person left the waitlist, or an admin removed the entry. */
    case Left = 'left';
}
