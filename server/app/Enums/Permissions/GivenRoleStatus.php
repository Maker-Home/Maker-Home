<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

/**
 * Where a holding of a role in date stands (docs/design.md PRM-7, PRM-8): it counts, or a certification its
 * role needs does not count for its holder, so it gives nothing until that is renewed. Worked out at each
 * read and never stored.
 */
enum GivenRoleStatus: string
{
    /** It counts: every certification its role needs counts for its holder, or its role needs none. */
    case Counting = 'counting';

    /** It is in date, and a certification its role needs does not count for its holder now. */
    case Stopped = 'stopped';
}
