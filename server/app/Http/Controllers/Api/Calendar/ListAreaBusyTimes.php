<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Calendar;

use App\Http\Requests\Calendar\ListAreaBusyTimesRequest;
use App\Http\Resources\Calendar\AreaBusyTimeList;
use App\Services\Events\AreaBusyTimes;
use App\Support\Refusal;

/**
 * Read the times areas are taken by private uses (docs/design.md EVT-25, EVT-26): for each meeting of a
 * private event held in an area that starts on a day of a span of at most 92 days, days where the
 * organization is, while the event is not canceled, the area by its id and name and the meeting's start
 * and end, in the order of its start. Nothing else of the event is answered: no title, text, host,
 * instructor, price, seats, category, picture, registration, nor any id of the event or its meetings, and
 * nothing groups one event's meetings. A calendar shows each as a time the area is taken. Anyone may read
 * it, and every caller is answered the same.
 */
final readonly class ListAreaBusyTimes
{
    /**
     * @param  AreaBusyTimes  $busyTimes  The times.
     */
    public function __construct(private AreaBusyTimes $busyTimes) {}

    /**
     * One page of them.
     *
     * @param  ListAreaBusyTimesRequest  $request  The span and the page.
     * @return AreaBusyTimeList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListAreaBusyTimesRequest $request): AreaBusyTimeList|Refusal
    {
        $page = $this->busyTimes->page($request->firstDay(), $request->lastDay(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new AreaBusyTimeList($page->items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
