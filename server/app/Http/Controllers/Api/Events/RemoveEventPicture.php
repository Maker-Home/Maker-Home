<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Models\Events\Event;
use App\Services\Events\EventPictures;
use App\Support\Refusal;

/**
 * Remove an event's picture (docs/design.md EVT-38): its file, then its record. Its address is not found
 * from then on. A canceled event's is removed too, so one that should not be shown can be taken down. A
 * change of a published event's picture is posted again where the place shows it.
 */
final readonly class RemoveEventPicture
{
    /**
     * @param  EventPictures  $pictures  Removes the picture.
     */
    public function __construct(private EventPictures $pictures) {}

    /**
     * Remove it.
     *
     * @param  Event  $eventId  The event the path names.
     * @return Refusal|null A refusal with code `notFound` where the event has no picture.
     */
    public function __invoke(Event $eventId): ?Refusal
    {
        $removed = $this->pictures->remove($eventId);

        return $removed instanceof Refusal ? $removed : null;
    }
}
