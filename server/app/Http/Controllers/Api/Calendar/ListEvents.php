<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\EventGround\RegistrationFacts;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\Calendar\ListEventsRequest;
use App\Http\Resources\Calendar\CalendarEventList;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventLists;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read the calendar (docs/design.md EVT-2, EVT-16, EVT-28, EVT-29): the published events with a meeting
 * that starts on a day of a span of at most 92 days, days where the organization is, each once, in the
 * order of that meeting, canceled ones included and marked until they are over, filtered by category, type,
 * course, who teaches them, whether they are free and how a person comes, and, where asked, only those not
 * yet over by the server's clock. Anyone may read it, and any site may. Events for
 * members are listed whole for a member, and for anyone else in the short form, its id, title, audience
 * and meetings alone; a filter on what the short form does not give leaves them out for that caller
 * (R402, API-5). Drafts and private events are on no list. Each whole answer gives both prices and says which the caller would pay; none
 * names a person but those who teach it, or carries an online link. Each gives the event's terms: when registration closes, until
 * when a cancel gives back everything, and the share after that. To a signed-in caller each also says what
 * the event is to them, as registering would answer it: registered, with where it stands; free to register;
 * or what is missing, in the words registering would refuse with, and whether they may take its
 * attendance. Where asked, the list holds only the
 * events the caller is registered for.
 */
final readonly class ListEvents
{
    /**
     * @param  EventLists  $lists  The calendar.
     * @param  EventAnswers  $answers  The answer for each.
     * @param  EventAudiences  $audiences  Whether the caller is a member, asked once.
     * @param  PersonRecords  $people  The person signed in.
     * @param  RegistrationFacts  $registrations  The events the caller is registered for, for the filter of their own.
     */
    public function __construct(
        private EventLists $lists,
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private PersonRecords $people,
        private RegistrationFacts $registrations,
    ) {}

    /**
     * One page of it.
     *
     * @param  ListEventsRequest  $request  The span, the filters and the page.
     * @return CalendarEventList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListEventsRequest $request): CalendarEventList|Refusal
    {
        $caller = Caller::of($request);
        $viewer = $this->audiences->viewerOf($caller);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        $filter = $request->filter();
        $own = $filter->mine && $person !== null ? $this->registrations->heldEventKeys($person) : [];
        $page = $this->lists->calendar($filter, $viewer->isMember(), $request->page(), $own);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new CalendarEventList($this->answers->calendar($page->items, $viewer, $person, asking: $caller), $page->nextCursor);
    }
}
