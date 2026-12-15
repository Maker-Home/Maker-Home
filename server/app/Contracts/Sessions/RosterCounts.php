<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Models\Sessions\Session;
use App\Support\Sessions\RosterCount;

/**
 * How a session's roster stands in numbers (docs/design.md EVT-9, POR-12), as the registrations part answers
 * it to the events part: how many are registered, how many are checked in and how many are marked
 * no-shows, each a count of people registered by name, and how many guests are among those
 * registered and those checked in. Worked out when asked, never stored.
 */
interface RosterCounts
{
    /**
     * The counts of some sessions.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, RosterCount> By the sessions' row keys, every session given among them.
     */
    public function getCountsBySession(array $sessions): array;
}
