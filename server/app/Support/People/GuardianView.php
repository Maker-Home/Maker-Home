<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Models\People\Person;

/**
 * A guardian with the ways to reach them, as a child's record names them (docs/design.md AGE-8, D186):
 * read together when asked and never stored. A value object.
 */
final readonly class GuardianView
{
    /**
     * @param  Person  $person  The guardian.
     * @param  ?string  $email  The address messages to them go to.
     * @param  ?string  $phone  Their phone number.
     */
    public function __construct(
        public Person $person,
        public ?string $email,
        public ?string $phone,
    ) {}
}
