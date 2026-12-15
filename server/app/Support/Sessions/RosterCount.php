<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Contracts\Sessions\RosterCounts;

/**
 * One session's roster in numbers ({@see RosterCounts}).
 */
final readonly class RosterCount
{
    /**
     * @param  int  $registered  How many registrations are not canceled: people registered by name.
     * @param  int  $checkedIn  How many are checked in.
     * @param  int  $noShows  How many are marked no-shows.
     * @param  int  $registeredGuests  How many guests those registrations bring.
     * @param  int  $guestsCheckedIn  How many guests came with the people checked in.
     * @param  int  $completed  How many registrations that are not canceled are marked completed.
     */
    public function __construct(
        public int $registered,
        public int $checkedIn,
        public int $noShows,
        public int $registeredGuests,
        public int $guestsCheckedIn,
        public int $completed = 0,
    ) {}
}
