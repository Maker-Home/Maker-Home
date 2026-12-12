<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\MembershipSort;
use App\Enums\Memberships\MembershipStatus;

/**
 * Which memberships a list asks for, and in what order (docs/design.md ADM-1, API-5).
 */
final readonly class MembershipFilter
{
    /**
     * @param  ?string  $planId  Only those on this plan, by its public id.
     * @param  ?MembershipStatus  $status  Only those of this status now.
     * @param  ?string  $householdId  Only those of this household, by its public id.
     * @param  ?MembershipSort  $sort  The order; the newest first when null.
     */
    public function __construct(
        public ?string $planId = null,
        public ?MembershipStatus $status = null,
        public ?string $householdId = null,
        public ?MembershipSort $sort = null,
    ) {}
}
