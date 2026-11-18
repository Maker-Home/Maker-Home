<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Models\Events\Event;

/**
 * What goes with a class's attendance being submitted (docs/design.md INS-2, POR-12), as the time entries
 * part answers it to the registrations part: submitting the attendance ends the class, so for a class that
 * is timed the moment of the submission is recorded as the stop of each instructor who started a meeting
 * and has no stop there, at each meeting whose times can still be taken at that moment. It runs inside the
 * submission's own transaction, with the class's row locked, so a submission that is refused records
 * nothing.
 */
interface ClassEnding
{
    /**
     * Record what ends with the class, as its attendance is submitted.
     *
     * @param  Event  $event  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    public function ending(Event $event, \DateTimeImmutable $at): void;
}
