<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

/**
 * Which sessions hold attendance (docs/design.md EVT-9), as the registrations part answers it to the sessions
 * part, so a change of a session's times never moves one that has a check-in or a no-show mark.
 */
interface SessionAttendance
{
    /**
     * Of some sessions, those with a person checked in, arrived and waiting to sign, or marked a no-show.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return list<int> The row keys of those that hold attendance, in the order given.
     */
    public function listWithAttendance(array $sessionKeys): array;
}
