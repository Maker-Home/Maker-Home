<?php

declare(strict_types=1);

namespace App\Contracts\Events;

/**
 * Which events hold attendance (docs/design.md EVT-9), as the registrations part answers it to the events
 * part, so a change of an event's times never moves one that has a check-in or a no-show mark.
 */
interface EventAttendance
{
    /**
     * Of some events, those with a person checked in, arrived and waiting to sign, or marked a no-show.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return list<int> The row keys of those that hold attendance, in the order given.
     */
    public function listWithAttendance(array $eventKeys): array;
}
