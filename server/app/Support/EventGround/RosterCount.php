<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Contracts\EventGround\RosterCounts;

/**
 * One event's roster in numbers ({@see RosterCounts}).
 */
final readonly class RosterCount
{
    /**
     * @param  int  $registered  How many registrations are not canceled: people registered by name.
     * @param  array<int, int>  $checkedIn  How many are checked in, by meeting row key; a meeting with none may be left out.
     * @param  array<int, int>  $noShows  How many are marked no-shows, by meeting row key; a meeting with none may be left out.
     * @param  int  $registeredGuests  How many guests those registrations bring.
     * @param  array<int, int>  $guestsCheckedIn  How many guests came with the people checked in, by meeting row key; a meeting with none may be left out.
     */
    public function __construct(
        public int $registered,
        public array $checkedIn,
        public array $noShows,
        public int $registeredGuests,
        public array $guestsCheckedIn,
    ) {}
}
