<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Contracts\People\Minors;
use App\Models\People\Person;

/**
 * What is on record of a person's age, for whether they are under 18 at a moment (docs/design.md AGR-8),
 * as {@see Minors} reads it: the person, whose date of birth is read first, and what is saved in its place.
 */
final readonly class AgeOnRecord
{
    /**
     * @param  Person  $person  The person.
     * @param  ?bool  $savedUnder18  Where no date of birth is on record, whether the age saved on them says
     *                               they are under 18: the age they stated, else the age band a plan added
     *                               them as; null where nothing is saved, or a date of birth is on record.
     */
    public function __construct(
        public Person $person,
        public ?bool $savedUnder18,
    ) {}

    /**
     * Whether any age is on record: a date of birth, or an age saved in its place.
     */
    public function isKnown(): bool
    {
        return $this->person->date_of_birth !== null || $this->savedUnder18 !== null;
    }
}
