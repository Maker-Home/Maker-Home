<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;

/**
 * The facts of a membership to be opened (docs/design.md MEM-6, MIG-14): who holds it, on which plan,
 * who pays, the household it covers on a family plan, and who bills it.
 */
final readonly class NewMembership
{
    /**
     * @param  Person  $holder  Who holds it.
     * @param  Plan  $plan  The plan.
     * @param  ?Person  $payer  Who pays; the household's payer, or the holder, when null.
     * @param  ?Household  $household  The household it covers; only on a family plan.
     * @param  MembershipBiller  $billedBy  Who bills it.
     * @param  ?string  $endsOn  The last day it runs, `Y-m-d`, where one is set.
     */
    public function __construct(
        public Person $holder,
        public Plan $plan,
        public ?Person $payer = null,
        public ?Household $household = null,
        public MembershipBiller $billedBy = MembershipBiller::Here,
        public ?string $endsOn = null,
    ) {}
}
