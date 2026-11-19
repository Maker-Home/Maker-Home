<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\People\AgeBand;

/**
 * A person's age and age band (docs/design.md AGE-1, AGE-2, PRM-9), derived from the date of birth and
 * the clock when asked and never stored, so a birthday changes them by itself (AGE-7). The day is the
 * organization's: a person turns a year older at midnight where the organization is. A person with no
 * recorded date of birth has no age, and nothing is assumed about them.
 */
interface PersonAges
{
    /**
     * The person's age in whole years on a day, or null with no date of birth.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $day  The day; only its date in the organization's zone counts.
     */
    public function ageOn(Person $person, \DateTimeImmutable $day): ?int;

    /**
     * The person's age today, or null with no date of birth.
     *
     * @param  Person  $person  The person.
     */
    public function age(Person $person): ?int;

    /**
     * The band the person is in on the organization's day of a moment, by the bands set now, or null with
     * no date of birth.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment; only its date in the organization's zone counts.
     */
    public function bandOn(Person $person, \DateTimeImmutable $at): ?AgeBand;

    /**
     * The band the person is in today, by the bands set now, or null with no date of birth.
     *
     * @param  Person  $person  The person.
     */
    public function band(Person $person): ?AgeBand;

    /**
     * Today, at midnight in the organization's zone: the day ages count from, for whatever must agree
     * with them, such as a person made as a given age.
     */
    public function today(): \DateTimeImmutable;

    /**
     * Every band, youngest first, as set now (AGE-2).
     *
     * @return list<AgeBand>
     */
    public function bands(): array;

    /**
     * Whether the person is 18 or older today by a recorded date of birth: false without one.
     *
     * @param  Person  $person  The person.
     */
    public function isKnownAdult(Person $person): bool;

    /**
     * Whether the person is under 18 today by a recorded date of birth: false without one.
     *
     * @param  Person  $person  The person.
     */
    public function isKnownUnder18(Person $person): bool;
}
