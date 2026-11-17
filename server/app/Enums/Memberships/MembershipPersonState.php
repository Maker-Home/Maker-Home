<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Where a person on a plan stands with their own sign-in (docs/design.md MEM-2, D273).
 */
enum MembershipPersonState: string
{
    /** On the plan, with no link to set up their sign-in asked for yet. */
    case Added = 'added';

    /** A link to set up their sign-in was asked for, and they have not signed in yet. */
    case LinkSent = 'linkSent';

    /** They have signed in at least once. */
    case SignedIn = 'signedIn';
}
