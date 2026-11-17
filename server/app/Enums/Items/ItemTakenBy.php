<?php

declare(strict_types=1);

namespace App\Enums\Items;

/**
 * Who may take an item (docs/design.md SVC-1, SVC-2, POR-20): members in good standing by themselves,
 * as an item starts, only a person an admin gives it to, or anyone, a member or not.
 */
enum ItemTakenBy: string
{
    /** A member in good standing takes it in the portal, and an admin may also give it. */
    case MembersInGoodStanding = 'membersInGoodStanding';

    /** Only an admin gives it to a person; nobody takes it by themselves. */
    case AdminsAssign = 'adminsAssign';

    /** Anyone takes it, a member or not: what recurs of it needs no membership and stops for none. */
    case Anyone = 'anyone';
}
