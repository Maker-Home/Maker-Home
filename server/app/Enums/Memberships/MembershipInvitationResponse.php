<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * The answer a person gives to an invitation to take a place on a plan (docs/design.md MEM-2, D271).
 */
enum MembershipInvitationResponse: string
{
    /** Take the place on the plan. */
    case Accepted = 'accepted';

    /** Do not take it. */
    case Declined = 'declined';
}
