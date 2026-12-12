<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\ComingEventCounts;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Events\EventType;
use App\Models\Events\Event;
use App\Services\TeachingOffers\TeacherNeeds;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\Events\CalendarFilter;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * The lists of events (docs/design.md EVT-2, ADM-1, API-5): the calendar, and every event for the admins.
 *
 * The calendar holds the published events with a meeting that starts on a day of the span, a day where
 * the organization is ({@see EventDays}), so a meeting late in the evening there is on that evening's day
 * whatever the day is in UTC. Each event is listed once, in the order of the first meeting it has in the
 * span, so a series is one line and two pages neither repeat nor skip one. A class is listed under its
 * course's categories and for its course's audience (R570). A canceled event is listed,
 * marked, until it is over. An event for members is listed to a member, and to anyone else only where
 * the list is filtered on nothing but what its short form gives, the span of days and whether it is still
 * to come (API-5, R402): a filter by category, course, type, free or how a person comes, or of the
 * caller's own, leaves it out for them. A draft and a private event are on no calendar. Asked for states,
 * the list keeps the events in them, and lists drafts and private events to a caller who reads every event
 * alone. Without a span, an event is placed by its first meeting, those with none last.
 *
 * It also counts the coming events that name each category, as every caller sees them whole
 * ({@see ComingEventCounts}).
 */
final readonly class EventLists implements ComingEventCounts
{
    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The records. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  EventRepository  $repository  The events a page names.
     * @param  EventDays  $days  The organization's days.
     * @param  EventCategoryRepository  $categories  A category asked for by its id.
     * @param  CourseRepository  $courses  A course asked for by its id.
     * @param  AreaRepository  $areas  An area asked for by its id.
     * @param  PersonRepository  $people  A person who teaches, asked for by their id.
     * @param  TeacherNeeds  $needs  The classes that need a teacher.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private EventRepository $repository,
        private EventDays $days,
        private EventCategoryRepository $categories,
        private CourseRepository $courses,
        private AreaRepository $areas,
        private PersonRepository $people,
        private TeacherNeeds $needs,
    ) {}

    /**
     * One page of the list of events: without a state, the calendar; with states, the events in one of
     * them, drafts and private events for a caller who reads every event alone.
     *
     * @param  CalendarFilter  $filter  The span, the states and the filters.
     * @param  bool  $members  Whether the caller is a member, who sees the events for members whole; anyone
     *                         else is given them in the short form, and only where the filter asks
     *                         nothing that form leaves out.
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  list<int>  $ownKeys  For a filter of the caller's own, the row keys of the events they hold a
     *                              registration for, as the registrations part answers them; none for a
     *                              caller nobody signed in.
     * @param  bool  $everyEvent  Whether the caller reads every event: they are listed drafts and private
     *                            events where a state asks for them, and every event whole.
     * @return ListPage<Event>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function calendar(CalendarFilter $filter, bool $members, PageRequest $request, array $ownKeys = [], bool $everyEvent = false): ListPage|Refusal
    {
        $inner = $this->calendarEvents($filter, $members, $ownKeys, $everyEvent);
        if ($inner === null) {
            return ListPage::empty($request);
        }

        return $this->paged($this->firstStarts($inner), $request);
    }

    /**
     * How many coming events name each of some categories: published, not private, not canceled, for
     * everyone by their own audience or their course's, with a meeting not yet over by the server's clock,
     * each named by its own categories or, for a class that follows its course, its course's (R570).
     *
     * @param  list<int>  $categoryKeys  The categories' row keys.
     * @return array<int, int> By the categories' row keys, every key given among them.
     */
    #[\Override]
    public function countByCategory(array $categoryKeys): array
    {
        if ($categoryKeys === []) {
            return [];
        }
        $now = CarbonImmutable::instance($this->days->now())->format(self::MOMENT);
        $connection = $this->connections->connection();
        $shown = static function (QueryBuilder $events) use ($now): void {
            $events->whereNotNull('events.published_at')->where('events.private', false)->whereNull('events.canceled_at')
                ->where(static function (QueryBuilder $forThem): void {
                    self::forAudiences($forThem, [EventAudience::Everyone->value]);
                })
                ->whereExists(static function (QueryBuilder $later) use ($now): void {
                    $later->from('event_meetings as later_meetings')->whereColumn('later_meetings.event_id', 'events.id')->where('later_meetings.ends_at', '>', $now);
                });
        };
        $own = $connection->table('events')
            ->join('event_category_links', 'event_category_links.event_id', '=', 'events.id')
            ->whereIn('event_category_links.event_category_id', $categoryKeys)
            ->select(['event_category_links.event_category_id as category_id', 'events.id as event_id']);
        $shown($own);
        $ofCourse = $connection->table('events')
            ->join('course_category_links', 'course_category_links.course_id', '=', 'events.course_id')
            ->whereNull('events.recorded_at')
            ->whereIn('course_category_links.event_category_id', $categoryKeys)
            ->select(['course_category_links.event_category_id as category_id', 'events.id as event_id']);
        $shown($ofCourse);
        $counts = array_fill_keys($categoryKeys, 0);
        $rows = $connection->table($own->union($ofCourse), 'named')
            ->groupBy('named.category_id')
            ->select(['named.category_id', $connection->raw('count(distinct named.event_id) as events')])
            ->get();
        foreach ($rows as $row) {
            if (is_numeric($row->category_id ?? null) && is_numeric($row->events ?? null)) {
                $counts[(int) $row->category_id] = (int) $row->events;
            }
        }

        return $counts;
    }

    /**
     * Where an event stands in the list of events a filter keeps (docs/design.md ADM-1, R526), as
     * {@see calendar()} lists them to the same caller: the events on either side, its place and the total.
     * It is placed by its first meeting in the span, or its first at all where it has none there, whether
     * or not the filter keeps it now.
     *
     * @param  CalendarFilter  $filter  The span, the states and the filters.
     * @param  Event  $event  The event.
     * @param  bool  $members  Whether the caller is a member, as {@see calendar()} takes it.
     * @param  list<int>  $ownKeys  For a filter of the caller's own, the row keys of the events they hold a registration for.
     * @param  bool  $everyEvent  Whether the caller reads every event.
     * @return Neighbors<Event>
     */
    public function calendarNeighbors(CalendarFilter $filter, Event $event, bool $members, array $ownKeys = [], bool $everyEvent = false): Neighbors
    {
        $inner = $this->calendarEvents($filter, $members, $ownKeys, $everyEvent);
        if ($inner === null) {
            return Neighbors::none();
        }
        $from = $filter->from === null ? null : $this->days->startOf($filter->from)->format(self::MOMENT);
        $until = $filter->until === null ? null : $this->days->startOf(EventDays::daysAfter($filter->until, 1))->format(self::MOMENT);
        $row = $this->connections->connection()->table('events')
            ->leftJoin('event_meetings', static function (JoinClause $join) use ($from, $until): void {
                $join->on('event_meetings.event_id', '=', 'events.id');
                if ($from !== null) {
                    $join->where('event_meetings.starts_at', '>=', $from);
                }
                if ($until !== null) {
                    $join->where('event_meetings.starts_at', '<', $until);
                }
            })
            ->where('events.id', $event->id)
            ->groupBy('events.id')
            ->select(['events.id as event_id', $this->connections->connection()->raw("coalesce(min(event_meetings.starts_at), (select min(own_meetings.starts_at) from event_meetings as own_meetings where own_meetings.event_id = events.id), 'infinity'::timestamptz) as first_start")])
            ->first();
        if (! $row instanceof \stdClass) {
            return Neighbors::none();
        }
        $placed = $this->pager->neighbors($this->ordered($this->firstStarts($inner)), $row);
        $keys = [];
        foreach ([$placed->previous, $placed->next] as $beside) {
            if ($beside instanceof \stdClass && is_numeric($beside->event_id ?? null)) {
                $keys[] = (int) $beside->event_id;
            }
        }
        $events = [];
        foreach ($this->repository->byKeys($keys) as $found) {
            $events[$found->id] = $found;
        }

        return $placed->map(static fn (mixed $beside): Event => $events[$beside instanceof \stdClass && is_numeric($beside->event_id ?? null) ? (int) $beside->event_id : 0]);
    }

    /**
     * The query of the events a filter of the list keeps for a caller, joined to their meetings in the
     * span; null where nothing is kept: a filter of the caller's own for one who holds no registration, or
     * a category, a course, an area, a person who teaches or a run's first event that is not on file.
     *
     * @param  CalendarFilter  $filter  The span, the states and the filters.
     * @param  bool  $members  Whether the caller is a member, as {@see calendar()} takes it.
     * @param  list<int>  $ownKeys  For a filter of the caller's own, the row keys of the events they hold a registration for.
     * @param  bool  $everyEvent  Whether the caller reads every event.
     */
    private function calendarEvents(CalendarFilter $filter, bool $members, array $ownKeys, bool $everyEvent): ?QueryBuilder
    {
        if ($filter->mine && $ownKeys === []) {
            return null;
        }
        $from = $filter->from === null ? null : $this->days->startOf($filter->from)->format(self::MOMENT);
        $until = $filter->until === null ? null : $this->days->startOf(EventDays::daysAfter($filter->until, 1))->format(self::MOMENT);
        $now = CarbonImmutable::instance($this->days->now())->format(self::MOMENT);
        $audiences = $members || $everyEvent || ! self::filtersUnseen($filter) ? [EventAudience::Everyone->value, EventAudience::Members->value] : [EventAudience::Everyone->value];
        // Only the meetings in the span are joined, so an event is placed by the first of them, and one with
        // none is placed last where no span is asked and kept out where one is.
        $inner = $this->connections->connection()->table('events')
            ->leftJoin('event_meetings', static function (JoinClause $join) use ($from, $until): void {
                $join->on('event_meetings.event_id', '=', 'events.id');
                if ($from !== null) {
                    $join->where('event_meetings.starts_at', '>=', $from);
                }
                if ($until !== null) {
                    $join->where('event_meetings.starts_at', '<', $until);
                }
            })
            ->where(static function (QueryBuilder $forThem) use ($audiences): void {
                self::forAudiences($forThem, $audiences);
            });
        if ($from !== null || $until !== null) {
            $inner->whereNotNull('event_meetings.event_id');
        }
        self::inStates($inner, $filter->states, $everyEvent, $now);
        if ($filter->audience !== null) {
            $audience = $filter->audience->value;
            $inner->where(static function (QueryBuilder $forThem) use ($audience): void {
                self::forAudiences($forThem, [$audience]);
            });
        }
        if ($filter->categoryId !== null) {
            $category = $this->categories->find($filter->categoryId);
            if ($category === null) {
                return null;
            }
            self::naming($inner, $category->key);
        }
        if ($filter->courseId !== null) {
            $course = $this->courses->find($filter->courseId);
            if ($course === null) {
                return null;
            }
            $inner->where('events.course_id', $course->key);
        }
        if ($filter->areaId !== null) {
            $area = $this->areas->find($filter->areaId);
            if ($area === null) {
                return null;
            }
            // An event held in the area on any of its meetings (EVT-25).
            $inner->where('events.place_type', EventPlaceType::Area->value)->whereExists(static fn (QueryBuilder $named): QueryBuilder => $named->selectRaw('1')
                ->from('event_meeting_areas')
                ->join('event_meetings', 'event_meetings.id', '=', 'event_meeting_areas.event_meeting_id')
                ->whereColumn('event_meetings.event_id', 'events.id')
                ->where('event_meeting_areas.area_id', $area->key));
        }
        if ($filter->instructorId !== null) {
            $instructor = $this->people->find($filter->instructorId);
            if ($instructor === null) {
                return null;
            }
            $inner->whereExists(static function (QueryBuilder $taught) use ($instructor): void {
                $taught->from('event_instructors')->whereColumn('event_instructors.event_id', 'events.id')->where('event_instructors.person_id', $instructor->id);
            });
        }
        if ($filter->firstOfRunId !== null && ! $this->ofRun($inner, $filter->firstOfRunId)) {
            return null;
        }
        if ($filter->type !== null) {
            $filter->type === EventType::ClassOfCourse ? $inner->whereNotNull('events.course_id') : $inner->whereNull('events.course_id');
        }
        if ($filter->needsTeacher !== null) {
            $this->needs->narrowEvents($inner, $filter->needsTeacher);
        }
        if ($filter->registration !== null) {
            $inner->where('events.registration', $filter->registration->value);
        }
        if ($filter->free !== null) {
            $filter->free ? self::free($inner) : self::notFree($inner);
        }
        if ($filter->mine) {
            $inner->whereIn('events.id', $ownKeys);
        }
        self::named($inner, $filter->words);
        if ($filter->comingOnly) {
            $inner->whereExists(static function (QueryBuilder $later) use ($now): void {
                $later->from('event_meetings as unended_meetings')->whereColumn('unended_meetings.event_id', 'events.id')->where('unended_meetings.ends_at', '>', $now);
            });
        }

        return $inner;
    }

    /**
     * Keep a query of events to the states asked for. None asked keeps the calendar's: the published events
     * that are not private, a canceled one until it is over. Each state asked is read as the admins' list
     * reads it, and a caller who does not read every event is kept to the published events that are not
     * private among them, so a draft and a private event are never listed to them.
     *
     * @param  QueryBuilder  $events  The query; changed in place.
     * @param  list<EventState>  $states  The states asked for; none for the calendar's.
     * @param  bool  $everyEvent  Whether the caller reads every event.
     * @param  string  $now  The moment of the read, as a query takes it.
     */
    private static function inStates(QueryBuilder $events, array $states, bool $everyEvent, string $now): void
    {
        if ($states === [] || ! $everyEvent) {
            $events->whereNotNull('events.published_at')->where('events.private', false);
        }
        if ($states === []) {
            $events->where(static function (QueryBuilder $shown) use ($now): void {
                $shown->whereNull('events.canceled_at')->orWhereExists(static function (QueryBuilder $later) use ($now): void {
                    $later->from('event_meetings as later_meetings')->whereColumn('later_meetings.event_id', 'events.id')->where('later_meetings.ends_at', '>', $now);
                });
            });

            return;
        }
        $events->where(static function (QueryBuilder $anyOf) use ($states): void {
            foreach ($states as $state) {
                $anyOf->orWhere(static function (QueryBuilder $in) use ($state): void {
                    self::inState($in, $state);
                });
            }
        });
    }

    /**
     * Keep a query of events to one state, as {@see Event::state()} works it out.
     *
     * @param  QueryBuilder  $events  The query, inside a group of its own; changed in place.
     * @param  EventState  $state  The state.
     */
    private static function inState(QueryBuilder $events, EventState $state): void
    {
        match ($state) {
            EventState::Draft => $events->whereNull('events.published_at')->whereNull('events.canceled_at')->where('events.private', false),
            EventState::Published => $events->whereNotNull('events.published_at')->whereNull('events.canceled_at'),
            EventState::Private => $events->where('events.private', true)->whereNull('events.canceled_at'),
            EventState::Canceled => $events->whereNotNull('events.canceled_at'),
        };
    }

    /**
     * Keep a query of events to one run: the events that name its first event, and that event.
     *
     * @param  QueryBuilder  $inner  The query; changed in place.
     * @param  string  $firstOfRunId  The public id of the run's first event.
     * @return bool False where no event has that id, so that nothing is kept.
     */
    private function ofRun(QueryBuilder $inner, string $firstOfRunId): bool
    {
        $first = $this->repository->find($firstOfRunId);
        if ($first === null) {
            return false;
        }
        $firstKey = $first->id;
        $inner->where(static function (QueryBuilder $run) use ($firstKey): void {
            $run->where('events.first_of_run_event_id', $firstKey)->orWhere(static function (QueryBuilder $own) use ($firstKey): void {
                $own->where('events.id', $firstKey)->whereNull('events.first_of_run_event_id');
            });
        });

        return true;
    }

    /**
     * A query of events joined to their meetings, grouped to one row of each: `event_id`, and
     * `first_start`, its first meeting's start, infinity where it has none, so that it sorts last.
     *
     * @param  QueryBuilder  $inner  The query; changed in place.
     */
    private function firstStarts(QueryBuilder $inner): QueryBuilder
    {
        return $inner->groupBy('events.id')->select(['events.id as event_id', $this->connections->connection()->raw("coalesce(min(event_meetings.starts_at), 'infinity'::timestamptz) as first_start")]);
    }

    /**
     * One page of the events a query of `event_id` and `first_start` names, by its first start and then by
     * its key.
     *
     * @param  QueryBuilder  $inner  The query.
     * @param  PageRequest  $request  The page.
     * @return ListPage<Event>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    private function paged(QueryBuilder $inner, PageRequest $request): ListPage|Refusal
    {
        $page = $this->pager->page($this->ordered($inner), $request);
        if ($page instanceof Refusal) {
            return $page;
        }
        $keys = [];
        foreach ($page->items as $row) {
            /** @var object{event_id: int} $row */
            $keys[] = (int) $row->event_id;
        }

        return $page->withItems($this->repository->byKeys($keys));
    }

    /**
     * A query of `event_id` and `first_start` as a list, by its first start and then by its key.
     *
     * @param  QueryBuilder  $inner  The query.
     */
    private function ordered(QueryBuilder $inner): QueryBuilder
    {
        return $inner->newQuery()->fromSub($inner, 'listed')->orderBy('first_start')->orderBy('event_id');
    }

    /**
     * Keep a query of events to those that name a category: an event that states its own by its own
     * links, a class that follows its course by its course's.
     *
     * @param  QueryBuilder  $events  The query; changed in place.
     * @param  int  $categoryKey  The category's row key.
     */
    private static function naming(QueryBuilder $events, int $categoryKey): void
    {
        $events->where(static function (QueryBuilder $named) use ($categoryKey): void {
            $named->whereExists(static function (QueryBuilder $links) use ($categoryKey): void {
                $links->from('event_category_links')->whereColumn('event_category_links.event_id', 'events.id')->where('event_category_links.event_category_id', $categoryKey);
            })->orWhereExists(static function (QueryBuilder $links) use ($categoryKey): void {
                $links->from('course_category_links')->whereColumn('course_category_links.course_id', 'events.course_id')->whereNull('events.recorded_at')->where('course_category_links.event_category_id', $categoryKey);
            });
        });
    }

    /**
     * Keep a query of events to those whose name holds every word, case ignored (EVT-2): a general event's
     * own title, and a class's that keeps what it ran at, the title it keeps; a class that follows its
     * course, its course's name, which is its title.
     *
     * @param  QueryBuilder  $events  The query; changed in place.
     * @param  list<string>  $words  The words; none for any name.
     */
    private static function named(QueryBuilder $events, array $words): void
    {
        foreach ($words as $word) {
            $pattern = '%'.addcslashes($word, '\\%_').'%';
            $events->where(static function (QueryBuilder $named) use ($pattern): void {
                $named->where('events.title', 'ilike', $pattern)->orWhere(static function (QueryBuilder $ofCourse) use ($pattern): void {
                    $ofCourse->whereNull('events.title')->whereExists(static function (QueryBuilder $courses) use ($pattern): void {
                        $courses->from('courses')->whereColumn('courses.id', 'events.course_id')->where('courses.name', 'ilike', $pattern);
                    });
                });
            });
        }
    }

    /**
     * Keep a query of events to those for one of some audiences: a general event and a class that keeps
     * what it ran at by its own, a class that follows its course by its course's (R570).
     *
     * @param  QueryBuilder  $events  The query, inside a group of its own; changed in place.
     * @param  list<string>  $audiences  The audiences kept, as stored.
     */
    private static function forAudiences(QueryBuilder $events, array $audiences): void
    {
        $events->whereIn('events.audience', $audiences)->orWhereExists(static function (QueryBuilder $courses) use ($audiences): void {
            $courses->from('courses')->whereColumn('courses.id', 'events.course_id')->whereNull('events.recorded_at')->whereIn('courses.audience', $audiences);
        });
    }

    /**
     * Keep a query of events to those that are free: a person just comes, or every pricing level it offers
     * costs nothing, materials fee included (EVT-5, EVT-43). It is the rule {@see EventRules} reads by, in
     * the query: a general event's own levels, a class's its course's, or those it recorded once it was over, each with a member's price of zero,
     * no materials fee above zero, and a nonmember's price of zero or none, or none asked where the event is
     * for members, by its own audience or what a class ran at or its course's, or private.
     *
     * @param  QueryBuilder  $events  The query; changed in place.
     */
    private static function free(QueryBuilder $events): void
    {
        $events->where(static fn (QueryBuilder $free): QueryBuilder => self::freeOf($free));
    }

    /**
     * Keep a query of events to those that are not free: every event {@see free()} leaves out.
     *
     * @param  QueryBuilder  $events  The query; changed in place.
     */
    private static function notFree(QueryBuilder $events): void
    {
        $events->whereNot(static fn (QueryBuilder $free): QueryBuilder => self::freeOf($free));
    }

    /**
     * The condition of being free, written so that it is true or false for every event and never unknown,
     * so that its negation keeps every other event.
     *
     * @param  QueryBuilder  $free  A group of its own; changed in place.
     */
    private static function freeOf(QueryBuilder $free): QueryBuilder
    {
        $everyone = EventAudience::Everyone->value;

        return $free->where(static fn (QueryBuilder $either): QueryBuilder => $either
            ->where('events.registration', EventRegistration::None->value)
            ->orWhereNotExists(static fn (QueryBuilder $priced): QueryBuilder => $priced->from('pricing_levels')
                ->whereNull('pricing_levels.retired_at')
                ->where(static fn (QueryBuilder $owned): QueryBuilder => $owned
                    ->where(static fn (QueryBuilder $own): QueryBuilder => $own->where(static fn (QueryBuilder $states): QueryBuilder => $states->whereNull('events.course_id')->orWhereNotNull('events.recorded_at'))->whereColumn('pricing_levels.event_id', 'events.id'))
                    ->orWhere(static fn (QueryBuilder $course): QueryBuilder => $course->whereNotNull('events.course_id')->whereColumn('pricing_levels.course_id', 'events.course_id')
                        ->whereNotExists(static fn (QueryBuilder $recorded): QueryBuilder => $recorded->from('pricing_levels as recorded')->whereColumn('recorded.event_id', 'events.id')->whereNotNull('events.recorded_at'))))
                ->where(static fn (QueryBuilder $costs): QueryBuilder => $costs
                    ->whereRaw('COALESCE(pricing_levels.member_price_amount, -1) <> 0')
                    ->orWhereRaw('COALESCE(pricing_levels.materials_fee_amount, 0) <> 0')
                    ->orWhere(static fn (QueryBuilder $nonmember): QueryBuilder => $nonmember
                        ->whereRaw('COALESCE(pricing_levels.nonmember_price_amount, 0) <> 0')
                        ->where('events.private', false)
                        ->whereRaw('(CASE WHEN events.course_id IS NULL OR events.recorded_at IS NOT NULL THEN events.audience ELSE (SELECT courses.audience FROM courses WHERE courses.id = events.course_id) END) = ?', [$everyone])))));
    }

    /**
     * Whether a filter of the calendar asks about what the short form of an event for members leaves out:
     * its category, course, type or area, whether it is free, how a person comes, whether the caller holds a
     * registration for it, who teaches it, or whether it needs a teacher.
     *
     * @param  CalendarFilter  $filter  The span and the filters.
     */
    private static function filtersUnseen(CalendarFilter $filter): bool
    {
        return $filter->categoryId !== null || $filter->courseId !== null || $filter->type !== null
            || $filter->registration !== null || $filter->free !== null || $filter->mine || $filter->instructorId !== null
            || $filter->needsTeacher !== null || $filter->areaId !== null;
    }
}
