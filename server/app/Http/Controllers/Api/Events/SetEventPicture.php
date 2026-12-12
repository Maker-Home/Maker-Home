<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\SetEventPictureRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventPictures;
use App\Services\Events\EventReadResources;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Set an event's picture, in place of the one it had (docs/design.md EVT-38, SEC-17): an event has one. Its
 * type is read from its bytes, whatever it is said to be, and its width and height from its own header. It
 * has a new id each time, and the earlier picture is removed in the same change. It is shown to everyone who
 * may read the event whole, and handed to each place the event is posted; a change of a published event's
 * picture is posted again where the place shows it. The answer is the event as reading it gives it to the
 * caller, which names the new picture, with its new tag.
 */
final readonly class SetEventPicture
{
    /**
     * @param  EventPictures  $pictures  Keeps the picture.
     * @param  EventReadResources  $resources  The event as reading it gives it to the caller.
     */
    public function __construct(
        private EventPictures $pictures,
        private EventReadResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetEventPictureRequest  $request  The picture.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                               large, too wide or tall, or empty; `eventCanceled` for a canceled event;
     *                               `requestTooLarge` for a body past what one request may carry;
     *                               `unavailable` when no file can be kept now, or when fewer bytes arrived
     *                               than the call stated.
     */
    public function __invoke(SetEventPictureRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $sent = $request->sentFile($this->pictures->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->pictures->set($eventId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : $this->resources->of([$eventId->refresh()], Caller::of($request))[0];
    }
}
