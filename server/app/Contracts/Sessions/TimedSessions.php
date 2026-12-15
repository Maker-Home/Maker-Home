<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Models\Sessions\Session;

/**
 * Whether a class is timed (docs/design.md INS-2, INS-3), as the instructor pay part answers it to the
 * events part: a class is timed where the pay arrangement in force for it, its own or else its program's,
 * is by the hour, by the hours really taught, and for a class whose attendance is submitted the one it kept
 * then. A flat fee, by the hours scheduled, any other type, none and none set are not timed. While the pay
 * arrangements' migration is pending, no class is timed.
 */
interface TimedSessions
{
    /**
     * Whether one session is timed.
     *
     * @param  Session  $session  The session.
     */
    public function isTimed(Session $session): bool;

    /**
     * Which of some sessions are timed, read in a fixed number of statements however many they are.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return list<int> The row keys of those that are timed.
     */
    public function listTimed(array $sessions): array;
}
