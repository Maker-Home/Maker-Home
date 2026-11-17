<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Where an invitation to take a place on a plan stands (docs/design.md MEM-2, D271).
 */
enum MembershipInvitationState: string
{
    /** Sent and not answered yet: it holds a place on the plan until it runs out. */
    case Pending = 'pending';

    /** Accepted: the person invited has their place on the plan. */
    case Accepted = 'accepted';

    /** Declined by the person invited. */
    case Declined = 'declined';

    /** Run out unanswered; the payer can send it again. */
    case Expired = 'expired';

    /** Canceled by the payer, or by an admin acting for them, before it was answered. */
    case Canceled = 'canceled';
}
