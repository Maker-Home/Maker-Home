<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * What a line of the type `membership` in a person's activity says happened (docs/design.md ADM-2, MEM-2,
 * MEM-6, MEM-7, MEM-10).
 */
enum MembershipActivity: string
{
    /** A membership began to cover the person: its first paid span began, or their place in its household did. */
    case Started = 'started';

    /** A change of the membership's plan took effect. */
    case PlanChanged = 'planChanged';

    /** The membership was canceled; it runs to the end of what is paid. */
    case Canceled = 'canceled';

    /** The membership ended: its last day passed. */
    case Ended = 'ended';

    /** The membership lapsed: its last paid day and its grace passed with no later span begun. */
    case Lapsed = 'lapsed';

    /** The person was suspended. */
    case Suspended = 'suspended';

    /** The person's suspension ended or was lifted. */
    case Reinstated = 'reinstated';
}
