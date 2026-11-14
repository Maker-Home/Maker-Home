<?php

declare(strict_types=1);

namespace App\Enums\Services;

/**
 * Who may take an extra service (docs/design.md SVC-1, SVC-2): members in good standing by themselves, as
 * a service starts, or only a person an admin gives it to.
 */
enum ServiceTakenBy: string
{
    /** A member in good standing takes it in the portal, and an admin may also give it. */
    case MembersInGoodStanding = 'membersInGoodStanding';

    /** Only an admin gives it to a person; nobody takes it by themselves. */
    case AdminsAssign = 'adminsAssign';
}
