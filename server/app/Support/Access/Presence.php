<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\People\Person;

/**
 * One person present at a place, with the moment of their last allowed check there within the window
 * asked (docs/design.md HW-10): read from the access record when asked, and never stored.
 */
final readonly class Presence
{
    /**
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $lastCheckAt  Their last allowed check at the place within the window.
     */
    public function __construct(
        public Person $person,
        public \DateTimeImmutable $lastCheckAt,
    ) {}
}
