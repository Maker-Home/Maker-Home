<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Models\Events\Event;
use App\Support\EventGround\ClassEndings;

/**
 * What goes with a class's attendance being submitted (docs/design.md INS-2, INS-3, POR-12), as the parts
 * that keep something of it answer it to the registrations part, each registered with {@see ClassEndings}
 * and none knowing another. Submitting the attendance ends the class: for a class that is timed the class
 * times record the moment of the submission as the stop of each instructor who started a meeting and has
 * no stop there, at each meeting whose times can still be taken at that moment; and the instructor pay part
 * keeps the pay arrangement and the shares in force. Each runs inside the submission's own transaction, with
 * the class's row locked, so a submission that is refused records nothing.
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
