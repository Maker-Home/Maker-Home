<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\CreateEventRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\EventListings\EventListingChoices;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Make an event (docs/design.md EVT-1, EVT-5, EVT-12, EVT-15, EVT-25, EVT-26, EVT-28, EVT-29): a draft, or
 * a private event, which holds its area and is never published. What the call leaves out is filled from a
 * previous event where one is named, else from the course, and is then the event's own. Every meeting holds
 * its area, and one at a time another event holds the area is answered as a double booking, naming that
 * event, and saved only where the caller says to save it anyway. Where it is posted when it is published is
 * written with it, or taken from the previous event where none is sent (EVT-13, EVT-38). The idempotency key
 * is required, so an event sent twice is made once.
 */
final readonly class CreateEvent
{
    /**
     * @param  EventBook  $book  The events.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     * @param  EventListingChoices  $choices  Where it is posted.
     * @param  ConnectionResolverInterface  $connections  The transaction the event and its choices are written in. Its default connection is asked at each call.
     */
    public function __construct(
        private EventBook $book,
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private EventListingChoices $choices,
        private ConnectionResolverInterface $connections,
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
     *                              area and its time; `unknownReference` naming the choice of a place
     *                              that is no option of it; `unavailable` where the previous event's
     *                              picture, which the event begins with a copy of, cannot be read or kept now.
     */
    public function __invoke(CreateEventRequest $request): ManagedEvent|Refusal
    {
        $choices = $request->listingChoices();
        $refused = $choices === null ? null : $this->choices->refusal(null, $choices);
        if ($refused !== null) {
            return $refused;
        }
        $event = $this->connections->connection()->transaction(function () use ($request, $choices): Event|Refusal {
            $event = $this->book->create($request->facts(), $request->fromEventId(), $request->place(), $request->meetings(), $request->allowDoubleBooking());
            $from = $request->fromEventId() === null ? null : $this->book->find($request->fromEventId());
            if ($event instanceof Event && $choices !== null) {
                $this->choices->write($event, $choices);
            } elseif ($event instanceof Event && $from !== null) {
                $this->choices->copy($event, $from);
            }

            return $event;
        });

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf(Caller::of($request)))[0];
    }
}
