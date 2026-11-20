<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Contracts\Permissions\InstructedRecord;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;

/**
 * A piece of hardware that may be pointed at an event, named by a path under that event (docs/design.md
 * HW-11, SEC-10): a record of the event, so who may point a tablet at a class is asked of the class, as a
 * check-in is, and never of the hardware. An instructor of the class reaches it through the relationship
 * `instructor`, and an admin by a role that gives the permission for every class; seeing hardware is not
 * asked.
 */
final readonly class HardwareAtEvent implements InstructedRecord
{
    /**
     * @param  Hardware  $hardware  The piece, not retired, of a type that is pointed at an event.
     * @param  Event  $event  The event the path names.
     */
    public function __construct(
        public Hardware $hardware,
        public Event $event,
    ) {}

    /**
     * The row key of the event the path names.
     */
    #[\Override]
    public function instructedEventKey(): int
    {
        return $this->event->id;
    }
}
