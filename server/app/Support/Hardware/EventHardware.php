<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Contracts\Permissions\InstructedRecord;
use App\Models\Events\Event;

/**
 * The hardware that may be pointed at an event, as a whole, as the event's list of it names it
 * (docs/design.md HW-11): a record of the event, so who may list it is asked of the class, as pointing one
 * piece is ({@see HardwareAtEvent}). An instructor of the class reaches it through the relationship
 * `instructor`, and an admin by a role that gives the permission for every class; the key of hardware
 * pointed at the class does not, since it is not one of the records such a key reaches.
 */
final readonly class EventHardware implements InstructedRecord
{
    /**
     * @param  Event  $event  The event the path names.
     */
    public function __construct(public Event $event) {}

    /**
     * The row key of the event the path names.
     */
    #[\Override]
    public function instructedEventKey(): int
    {
        return $this->event->id;
    }
}
