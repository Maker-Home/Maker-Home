<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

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
 * order of that meeting, canceled ones included and marked until they are over, filtered by category, kind,
 * course, whether they are free and how a person comes, and, where asked, only those not yet over by the
 * server's clock. Anyone may read it, and any site may. Events for
 * members are listed for a member alone, and for anyone else are left out with no count; drafts and
 * private events are on no list. Each answer gives both prices and says which the caller would pay; none
 * names a person or carries an online link.
 */
final readonly class ListEvents
{
    /**
     * @param  EventLists  $lists  The calendar.
     * @param  EventAnswers  $answers  The answer for each.
     * @param  EventAudiences  $audiences  Whether the caller is a member, asked once.
     */
    public function __construct(
        private EventLists $lists,
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * One page of it.
     *
     * @param  ListEventsRequest  $request  The span, the filters and the page.
     * @return CalendarEventList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListEventsRequest $request): CalendarEventList|Refusal
    {
        $viewer = $this->audiences->viewerOf(Caller::of($request));
        $page = $this->lists->calendar($request->filter(), $viewer->isMember(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new CalendarEventList($this->answers->calendar($page->items, $viewer), $page->nextCursor);
    }
}
