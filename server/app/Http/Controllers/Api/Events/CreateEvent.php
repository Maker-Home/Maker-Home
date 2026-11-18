<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\CreateEventRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make an event (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-25, EVT-26, EVT-28, EVT-29): a draft, or
 * a private event, which holds its area and is never published. What the call leaves out is filled from a
 * previous event where one is named, else from the course, and is then the event's own. Every meeting holds
 * its area, and one at a time another event holds the area is answered as a double booking, naming that
 * event, and saved only where the caller says to save it anyway. The idempotency key is required, so an
 * event sent twice is made once.
 */
final readonly class CreateEvent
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
     * Make it.
     *
     * @param  CreateEventRequest  $request  The event, and the request, which names the caller.
     * @return ManagedEvent|Refusal A refusal: `unknownReference` naming the field for a previous event, a
     *                              category, a course or an area not on record or retired;
     *                              `currencyRefused` naming the price; `ageBandUnknown` naming
     *                              `ageLines`; `malformed` for no category, or a meeting with no end and
     *                              no length to take it from; `areaClash` naming the event that holds the
     *                              area and its time.
     */
    public function __invoke(CreateEventRequest $request): ManagedEvent|Refusal
    {
        $event = $this->book->create($request->facts(), $request->fromEventId(), $request->place(), $request->meetings(), $request->allowDoubleBooking());

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf(Caller::of($request)))[0];
    }
}
