<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Support\PublicId;

/**
 * A change of a membership's plan with everything an answer about it names (docs/design.md MEM-7): the
 * public ids of its membership, invoice and charge, its two plans, and the person its membership belongs to
 * now, whose record it is part of.
 */
final readonly class PlanChangeView
{
    /**
     * @param  MembershipPlanChange  $change  The change.
     * @param  PublicId  $membershipId  Its membership's id.
     * @param  Plan  $from  The plan it moves from.
     * @param  Plan  $to  The plan it moves to.
     * @param  ?PublicId  $invoiceId  Its invoice's id, for a change made at once.
     * @param  ?PublicId  $chargeId  Its charge's id, where one was ordered.
     * @param  PublicId  $belongsTo  The person its membership belongs to now.
     */
    public function __construct(
        public MembershipPlanChange $change,
        public PublicId $membershipId,
        public Plan $from,
        public Plan $to,
        public ?PublicId $invoiceId,
        public ?PublicId $chargeId,
        public PublicId $belongsTo,
    ) {}
}
