<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\ReadManagedEventNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Events\Event;
use App\Services\Events\EventLists;
use App\Services\Events\EventRules;
use App\Services\Lists\DayRanges;

/**
 * Read where an event stands in the admins' list of every event (docs/design.md ADM-1, R526): the events
 * before and after it under the list's own filters and order, by first meeting, its place and the total,
 * so that an event's page can step through the list it was opened from. Each neighbor is named by its
 * title. The list is worked out afresh and nothing is kept. An event that is no longer in the list keeps
 * its place by its own first meeting.
 */
final readonly class ReadManagedEventNeighbors
{
    /**
     * @param  EventLists  $lists  The list.
     * @param  EventRules  $rules  Each neighbor's title, a class's its course's name.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private EventLists $lists,
        private EventRules $rules,
        private DayRanges $ranges,
    ) {}

    /**
     * The event's place.
     *
     * @param  ReadManagedEventNeighborsRequest  $request  The list's filters.
     * @param  Event  $eventId  The event the path named.
     */
    public function __invoke(ReadManagedEventNeighborsRequest $request, Event $eventId): ListNeighbors
    {
        $neighbors = $this->lists->managedNeighbors($request->filter($this->ranges), $eventId);
        $rules = $this->rules->of(array_values(array_filter([$neighbors->previous, $neighbors->next], static fn (mixed $event): bool => $event instanceof Event)));

        return ListNeighbors::of($neighbors->map(static fn (Event $event): ListNeighbor => new ListNeighbor($event->publicId(), $rules[$event->id]->title)));
    }
}
