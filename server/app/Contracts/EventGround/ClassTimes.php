<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Models\Events\Event;

/**
 * How long each instructor of a class taught it (docs/design.md INS-2, INS-4), as the class times part
 * answers it to the instructor pay part: for each meeting, the stop recorded or else the scheduled end,
 * less the start recorded or else the scheduled start, never below nothing, added up over the class's
 * meetings. A time not recorded, as at every meeting of a class that is not timed, is the scheduled one.
 * While the class times' migration is pending, every time is the scheduled one.
 */
interface ClassTimes
{
    /**
     * The seconds each of some people taught a class.
     *
     * @param  Event  $event  The class.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, int> By the people's row keys, every one given among them.
     */
    public function secondsTaught(Event $event, array $personKeys): array;
}
