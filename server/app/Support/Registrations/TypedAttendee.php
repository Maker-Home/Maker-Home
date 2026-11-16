<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\People\Person;

/**
 * Someone a buyer not on record would register, as typed (docs/design.md EVT-4, AGE-6): the buyer
 * themselves or one of their children, by the name and the day of birth typed, with the field of the
 * input a refusal about them names. Nothing of it is kept on record until the purchase is completed.
 */
final readonly class TypedAttendee
{
    /**
     * @param  string  $name  The name typed.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day of birth typed; null where none was.
     * @param  bool  $isBuyer  Whether this is the buyer, and not a child of theirs.
     * @param  string  $field  The field of the input a refusal about them names.
     */
    public function __construct(
        public string $name,
        public ?\DateTimeImmutable $dateOfBirth,
        public bool $isBuyer,
        public string $field,
    ) {}

    /**
     * The person as typed, never saved, so an age is worked out from it by the one rule that works out
     * every age.
     */
    public function asTyped(): Person
    {
        return new Person(['name' => $this->name, 'date_of_birth' => $this->dateOfBirth?->format('Y-m-d')]);
    }
}
