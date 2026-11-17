<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\MembershipPersonState;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * A person on a plan beside its payer, with everything an answer about them names (docs/design.md MEM-2,
 * D273): the person, the age band they were added as, where they stand with their own sign-in, and the
 * person the membership belongs to now, whose record it is part of.
 */
final readonly class PlanPersonView
{
    /**
     * @param  Person  $person  The person.
     * @param  ?int  $ageBand  The age the band they were added as starts at; null for a place given otherwise.
     * @param  MembershipPersonState  $state  Where they stand with their own sign-in.
     * @param  PublicId  $belongsTo  The person the membership belongs to now.
     */
    public function __construct(
        public Person $person,
        public ?int $ageBand,
        public MembershipPersonState $state,
        public PublicId $belongsTo,
    ) {}
}
