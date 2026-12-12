<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Events\EventState;
use App\Models\Events\Event;
use App\Services\Events\EventLists;
use App\Services\Events\EventRepository;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Events\CalendarFilter;
use App\Support\Events\EventCategoryDetails;
use App\Support\Refusal;

/**
 * The events of the sample set that are there already, read through the events part's list of events as a
 * caller who reads every event reads it, every state included: those that name one of the set's categories, by title, each title's
 * first first.
 */
final readonly class SampleEventsFound
{
    /**
     * @param  EventLists  $lists  The list of events.
     * @param  EventRepository  $repository  Each event's meetings.
     */
    public function __construct(
        private EventLists $lists,
        private EventRepository $repository,
    ) {}

    /**
     * The events that name one of some categories, by title, with the start of each one's first meeting.
     *
     * @param  array<string, EventCategoryDetails>  $categories  The categories.
     * @return array<string, list<array{event: Event, start: \DateTimeImmutable}>>
     */
    public function byTitle(array $categories): array
    {
        $events = [];
        foreach ($categories as $category) {
            foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar(new CalendarFilter(null, null, categoryId: $category->id, states: EventState::cases()), true, $page, everyEvent: true)) as $event) {
                $events[$event->id] = $event;
            }
        }
        $meetings = $this->repository->meetingsOf(array_values($events));
        $found = [];
        foreach ($events as $key => $event) {
            if (isset($meetings[$key][0])) {
                $found[$this->repository->rulesOf($event)->title][] = ['event' => $event, 'start' => $meetings[$key][0]->starts_at->toDateTimeImmutable()];
            }
        }
        foreach ($found as $title => $list) {
            usort($list, static fn (array $one, array $other): int => $one['start'] <=> $other['start']);
            $found[$title] = $list;
        }

        return $found;
    }
}
