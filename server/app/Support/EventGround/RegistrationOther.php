<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Contracts\EventGround\RegistrationFacts;
use App\Models\People\Person;
use App\Support\Refusal;

/**
 * Another person the caller may register for an event, as the registrations part answers it
 * ({@see RegistrationFacts::othersOf()}; docs/design.md EVT-3, EVT-12): who they are, whether they are under
 * 18, and whether registering them now would pass every check asked of them alone, with what registering
 * would answer where it would not.
 */
final readonly class RegistrationOther
{
    /**
     * @param  Person  $person  The person.
     * @param  bool  $under18  Whether they are under 18 now, as the permission function reads it.
     * @param  ?Refusal  $whyNot  What registering them now would answer where it would not pass; null where it would.
     */
    public function __construct(
        public Person $person,
        public bool $under18,
        public ?Refusal $whyNot,
    ) {}
}
