<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\Households;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PlanChildren;
use App\Contracts\SignIn\SignInSessions;
use App\Models\People\Person;
use App\Support\People\AgeBand;

/**
 * The children a payer added to a plan (docs/design.md MEM-2, D273): read from the place they hold now, which
 * keeps the band they were added as, and from whether they have signed in, which the sign-in part answers.
 * Nothing is stored about it, so a first sign-in ends it by itself (P6).
 */
final readonly class PlanChildService implements PlanChildren
{
    /** The age a child's band ends by (MEM-2). */
    private const int ADULT_AGE = 18;

    /**
     * @param  Households  $households  The place a person holds.
     * @param  PersonAges  $ages  The bands as set now.
     * @param  SignInSessions  $sessions  Whether a person has signed in.
     */
    public function __construct(
        private Households $households,
        private PersonAges $ages,
        private SignInSessions $sessions,
    ) {}

    /**
     * Whether a person is a child a payer added who has never signed in.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function awaitsSignIn(Person $person): bool
    {
        $place = $this->households->placeOf($person);
        if ($place === null || $place->added_as_age_band === null || ! $this->isChildBand($place->added_as_age_band)) {
            return false;
        }

        return $this->sessions->everSignedIn([$person->id]) === [];
    }

    /**
     * Whether an age band makes a child on a plan.
     *
     * @param  int  $ageBand  The age the band starts at.
     */
    #[\Override]
    public function isChildBand(int $ageBand): bool
    {
        $bands = array_values(array_filter($this->ages->bands(), static fn (AgeBand $band): bool => $band->from === $ageBand));
        if ($bands === []) {
            return $ageBand < self::ADULT_AGE;
        }

        return $bands[0]->until !== null && $bands[0]->until <= self::ADULT_AGE;
    }

    /**
     * Whether a date of birth puts a person outside the age band they were added to their place in. A band
     * that starts no band now runs from its start with no end, as the accept reads it.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $dateOfBirth  The day they give.
     */
    #[\Override]
    public function outsideAddedBand(Person $person, \DateTimeImmutable $dateOfBirth): bool
    {
        $place = $this->households->placeOf($person);
        if ($place === null || $place->added_as_age_band === null) {
            return false;
        }
        $added = (int) $place->added_as_age_band;
        $bands = array_values(array_filter($this->ages->bands(), static fn (AgeBand $band): bool => $band->from === $added));
        $band = $bands[0] ?? new AgeBand($added, null);
        $firstDay = new \DateTimeImmutable($place->first_day.' 12:00', $this->ages->today()->getTimezone());
        $age = $this->ages->ageOn(new Person(['date_of_birth' => $dateOfBirth->format('Y-m-d')]), $firstDay);

        return $age === null || ! $band->contains($age);
    }

    /**
     * Whether the place a person holds now was added in a child's age band.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function addedAsChild(Person $person): bool
    {
        $place = $this->households->placeOf($person);

        return $place !== null && $place->added_as_age_band !== null && $this->isChildBand((int) $place->added_as_age_band);
    }
}
