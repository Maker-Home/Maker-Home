<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;

/**
 * A check-in that waits on the waiver, as a signature request is made for it under the event's lock
 * (docs/design.md AGR-6): the class, the check-in as stored and locked, and the person who waits.
 */
final readonly class WaitingCheckIn
{
    /**
     * @param  Event  $event  The class, locked for share.
     * @param  EventCheckIn  $checkIn  The check-in, locked for update.
     * @param  Person  $person  The person registered, who waits on the waiver.
     */
    public function __construct(
        public Event $event,
        public EventCheckIn $checkIn,
        public Person $person,
    ) {}
}
