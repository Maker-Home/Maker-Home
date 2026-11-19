<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Http\Resources\Memberships\PlanSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\PublicId;

/**
 * Enough of a membership to name it (docs/design.md MIG-16): its id, the person who holds it and its plan.
 */
final readonly class MembershipSummary
{
    /**
     * @param  PublicId  $id  The membership's id.
     * @param  PersonSummary  $person  Who holds it.
     * @param  PlanSummary  $plan  Its plan.
     */
    public function __construct(
        public PublicId $id,
        public PersonSummary $person,
        public PlanSummary $plan,
    ) {}
}
