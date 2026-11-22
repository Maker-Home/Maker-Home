<?php

declare(strict_types=1);

namespace App\Http\Resources\Requirements;

use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Derived;

/**
 * What some holders require of one person (docs/design.md CERT-15): the person, and each requirement of each holder
 * asked for, the holders in the order asked and each one's in its order, with whether the person meets it now. They
 * are few, so they come whole, in one answer, given only to a caller who may grant each holder to that person.
 */
final readonly class PersonRequirementList
{
    /**
     * @param  PersonSummary  $person  The person.
     * @param  list<PersonRequirement>  $items  Each requirement, with what it comes from and whether the person meets it now; empty where nothing asked for requires anything.
     */
    public function __construct(
        public PersonSummary $person,
        #[Derived] public array $items,
    ) {}
}
