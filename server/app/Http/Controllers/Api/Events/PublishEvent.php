<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Publish an event (docs/design.md EVT-1, EVT-2): it is then on the calendar, and `event.published` is
 * announced. It needs a meeting that has not ended, a place and, where a person registers here, a member's
 * price and, unless it is for members, a nonmember's. A private event is never published. One published
 * already is answered as it stands and announces nothing; a published event is never taken back, but
 * canceled.
 */
final readonly class PublishEvent
{
    /**
     * @param  EventBook  $book  The events.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     */
    public function __construct(
        private EventBook $book,
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * Publish it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal: `eventCanceled`; `privateNotPublished`; `eventEnded`;
     *                              `eventIncomplete` naming each thing missing.
     */
    public function __invoke(Request $request, Event $eventId): ManagedEvent|Refusal
    {
        $event = $this->book->publish($eventId);

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf(Caller::of($request)))[0];
    }
}
