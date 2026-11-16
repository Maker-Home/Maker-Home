<?php

declare(strict_types=1);

namespace App\Support\Registrations;

/**
 * A child a buyer not on record registers along with themselves, as typed (docs/design.md EVT-4, AGE-6):
 * a name and a date of birth, and nothing else. Nobody is made of it until the purchase is completed.
 */
final readonly class TypedChild
{
    /**
     * @param  string  $name  The child's name, as typed.
     * @param  \DateTimeImmutable  $dateOfBirth  The day the child was born.
     */
    public function __construct(
        public string $name,
        public \DateTimeImmutable $dateOfBirth,
    ) {}
}
