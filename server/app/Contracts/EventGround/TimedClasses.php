<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Models\Events\Event;

/**
 * Whether a class is timed (docs/design.md INS-2, INS-3), as the instructor pay part answers it to the
 * events part: a class is timed where the pay arrangement in force for it, its own or else its course's,
 * is by the hour, by the hours really taught, and for a class whose attendance is submitted the one it kept
 * then. A flat fee, by the hours scheduled, any other type, none and none set are not timed. While the pay
 * arrangements' migration is pending, no class is timed.
 */
interface TimedClasses
{
    /**
     * Whether one event is timed.
     *
     * @param  Event  $event  The event.
     */
    public function isTimed(Event $event): bool;

    /**
     * Which of some events are timed, read in a fixed number of statements however many they are.
     *
     * @param  list<Event>  $events  The events.
     * @return list<int> The row keys of those that are timed.
     */
    public function timedOf(array $events): array;
}
