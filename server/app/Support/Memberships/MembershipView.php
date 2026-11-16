<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * A membership with everything an answer about it names (docs/design.md MEM-6): its holder, its plan,
 * the public ids of its household and of whoever assigned it, its facts, its standing at the moment it
 * was read, when the import source last brought it, and why its renewal is held.
 */
final readonly class MembershipView
{
    /**
     * @param  Membership  $membership  The membership.
     * @param  Person  $holder  Who holds it.
     * @param  Plan  $plan  Its plan.
     * @param  ?PublicId  $householdId  The household it covers, if any.
     * @param  ?PublicId  $assignedById  The admin who assigned it, if it was assigned.
     * @param  MembershipFacts  $facts  Its spans and end.
     * @param  Standing  $standing  Its standing at the moment read.
     * @param  ?\DateTimeImmutable  $lastBroughtAt  When the import source last brought it; null when never, or billed here.
     * @param  list<RenewalHoldReason>  $renewalHoldReasons  Why the billing schedule does not renew it by itself now; empty where nothing holds it.
     */
    public function __construct(
        public Membership $membership,
        public Person $holder,
        public Plan $plan,
        public ?PublicId $householdId,
        public ?PublicId $assignedById,
        public MembershipFacts $facts,
        public Standing $standing,
        public ?\DateTimeImmutable $lastBroughtAt = null,
        public array $renewalHoldReasons = [],
    ) {}
}
