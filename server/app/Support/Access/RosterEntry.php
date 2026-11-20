<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\Areas\Area;
use App\Models\People\Person;

/**
 * One person on the roster of who is in the building (docs/design.md HW-10): the area at the top they are
 * in, which their latest allowed check names, and that check's moment. Worked out when asked, never stored.
 */
final readonly class RosterEntry
{
    /**
     * @param  Person  $person  The person.
     * @param  Area  $area  The area at the top their latest allowed check was in.
     * @param  \DateTimeImmutable  $lastCheckAt  That check's moment.
     */
    public function __construct(
        public Person $person,
        public Area $area,
        public \DateTimeImmutable $lastCheckAt,
    ) {}
}
