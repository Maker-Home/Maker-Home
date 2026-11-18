<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Models\Events\Event;
use App\Support\EventGround\RosterCount;

/**
 * How a class's roster stands in numbers (docs/design.md EVT-9, POR-12), as the registrations part answers
 * it to the events part: how many are registered, and at each meeting how many are checked in and how many
 * are marked no-shows, each a count of people registered by name, and how many guests are among those
 * registered and those checked in. Worked out when asked, never stored.
 */
interface RosterCounts
{
    /**
     * The counts of some events.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, RosterCount> By the events' row keys, every event given among them.
     */
    public function countsOf(array $events): array;
}
