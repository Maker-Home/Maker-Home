<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Contracts\Authorizer;
use App\Contracts\Events\RegistrationDetails;
use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Calendar\ListEventsRequest;
use App\Http\Resources\Calendar\CalendarEventList;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventLists;
use App\Services\Events\EventResources;
use App\Services\Events\Practice\PracticeClasses;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List events (docs/design.md EVT-2, EVT-16, EVT-28, EVT-29, ADM-1, API-25). Without a state it is the
 * calendar: the published events that are not private, canceled ones included and marked until they are
 * over. A state, or several, keeps the events in one of them; drafts and private events are listed only to
 * a caller who reads every event, and any other caller gets only the published and canceled events they
 * could read. A span of days, days where the organization is, keeps the events with a meeting that starts
 * on one of them, at most 92 days where both ends are sent to a caller who does not read every event, and
 * either end may be left out for a span open on that side. Each event is listed once, in the order of the first meeting it has in the span, the first
 * it has at all where no span is sent, those with no meeting last, then by its id. The list is searched by
 * the event's name, every word found in it, case ignored, and filtered by state, audience, category, type, course, area, who teaches them, whether they are free and how a person
 * comes, and, where asked, only those not yet over by the server's clock. Anyone may read it, and any site
 * may. Events for members are listed whole for a member, and for anyone else in the short form, its id,
 * title, audience, meetings and a class's course alone; a filter on what the short form does not give
 * leaves them out for that caller, and the filter by course keeps them, since anyone reads a course
 * (R402, API-5, EVT-17). Each whole answer gives both prices and says which the caller would pay; none
 * names a person but those who teach it. Each gives the event's terms: when registration closes, until
 * when a cancel gives back everything, and the share after that. To a signed-in caller each also says what
 * the event is to them, as registering would answer it: registered, with where it stands; free to register;
 * or what is missing, in the words registering would refuse with, and whether they may take its
 * attendance. Where asked, the list holds only the events the caller is registered for.
 *
 * Filtered to the caller as the instructor, on a span that holds today, the first page also holds the caller's
 * practice class, in its place by its start, and the total counts it, for a person to whom teaching is offered
 * (EVT-48); no other list holds it.
 *
 * A caller who reads every event, an admin who runs events by a role whose powers are live, their personal
 * token, or a key given the permission, is listed every event whole whatever its audience, with the facts
 * that manage it as the read gives them, where it is posted aside: its state, whether it is private, its
 * online link and the rest. No other caller is given any of these, an online link included, and the filter
 * by run, which reads the event's run that only such a caller is shown, is refused to any other.
 */
final readonly class ListEvents
{
    /**
     * @param  EventLists  $lists  The calendar.
     * @param  EventResources  $resources  The answer for each.
     * @param  EventAudiences  $audiences  Whether the caller is a member, and whether they read every event, each asked once, and the stamp of a use where a draft or a private event is given.
     * @param  PersonRepository  $people  The person signed in.
     * @param  RegistrationDetails  $registrations  The events the caller is registered for, for the filter of their own.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     * @param  Authorizer  $permissions  Whether the caller reads every event, as the filter by run asks.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PracticeClasses  $practice  The practice class's row, where it is listed.
     */
    public function __construct(
        private EventLists $lists,
        private EventResources $resources,
        private EventAudiences $audiences,
        private PersonRepository $people,
        private RegistrationDetails $registrations,
        private DayRanges $ranges,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PracticeClasses $practice,
    ) {}

    /**
     * One page of it.
     *
     * @param  ListEventsRequest  $request  The span, the states, the filters and the page.
     * @return CalendarEventList|Refusal A refusal: `permissionMissing` for the filter by run from a caller
     *                                   who does not read every event, which shows an event's run;
     *                                   `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListEventsRequest $request): CalendarEventList|Refusal
    {
        $caller = Caller::of($request);
        $filter = $request->filter($this->ranges);
        if ($filter->firstOfRunId !== null) {
            $held = $this->permissions->checkAllRecords($caller, Permission::EventsEventView);
            if ($held !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->countPermissionRefusal($caller->logName());
                });

                return $held;
            }
        }
        $viewer = $this->audiences->viewerOf($caller);
        $everyEvent = $this->audiences->readsEveryEvent($caller);
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);
        $own = $filter->mine && $person !== null ? $this->registrations->listRegisteredEventKeys($person) : [];
        $page = $this->lists->calendar($filter, $viewer->isMember(), $request->page(), $own, $everyEvent);
        if ($page instanceof Refusal) {
            return $page;
        }
        if ($everyEvent) {
            $this->audiences->stampWhereHidden($caller, $page->items);
        }

        $listed = new CalendarEventList($this->resources->calendar($page->items, $viewer, $person, asking: $caller, everyEvent: $everyEvent, withItems: $filter->mine), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);

        return $this->practice->withRow($caller, $filter, $listed);
    }
}
