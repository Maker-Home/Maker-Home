<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\EventCategoryBook;
use App\Contracts\People\PersonRecords;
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
use App\Support\Events\ManagedFilter;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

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
 * caller's own, leaves it out for them. A draft and a private event are on no calendar. The admins' list
 * holds every event, private ones included, by its first meeting, those with none last.
 */
final readonly class EventLists
{
    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The records. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  EventBook  $book  The events a page names.
     * @param  EventDays  $days  The organization's days.
     * @param  EventCategoryBook  $categories  A category asked for by its id.
     * @param  CourseBook  $courses  A course asked for by its id.
     * @param  AreaBook  $areas  An area asked for by its id.
     * @param  PersonRecords  $people  A person who teaches, asked for by their id.
     * @param  TeacherNeeds  $needs  The classes that need a teacher.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private EventBook $book,
        private EventDays $days,
        private EventCategoryBook $categories,
        private CourseBook $courses,
        private AreaBook $areas,
        private PersonRecords $people,
        private TeacherNeeds $needs,
    ) {}

    /**
     * One page of the calendar.
     *
     * @param  CalendarFilter  $filter  The span and the filters.
     * @param  bool  $members  Whether the caller is a member, who sees the events for members whole; anyone
     *                         else is given them in the short form, and only where the filter asks
     *                         nothing that form leaves out.
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  list<int>  $ownKeys  For a filter of the caller's own, the row keys of the events they hold a
     *                              registration for, as the registrations part answers them; none for a
     *                              caller nobody signed in.
     * @return ListPage<Event>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function calendar(CalendarFilter $filter, bool $members, PageRequest $request, array $ownKeys = []): ListPage|Refusal
    {
        if ($filter->mine && $ownKeys === []) {
            return new ListPage([], null);
        }
        $from = $this->days->startOf($filter->from)->format(self::MOMENT);
        $until = $this->days->startOf(EventDays::daysAfter($filter->until, 1))->format(self::MOMENT);
        $now = CarbonImmutable::instance($this->days->now())->format(self::MOMENT);
        $audiences = $members || ! self::filtersUnseen($filter) ? [EventAudience::Everyone->value, EventAudience::Members->value] : [EventAudience::Everyone->value];
        $inner = $this->connections->connection()->table('events')
            ->join('event_meetings', 'event_meetings.event_id', '=', 'events.id')
            ->whereNotNull('events.published_at')
            ->where('events.private', false)
            ->where('event_meetings.starts_at', '>=', $from)
            ->where('event_meetings.starts_at', '<', $until)
            ->where(static function (QueryBuilder $forThem) use ($audiences): void {
                self::forAudiences($forThem, $audiences);
            })
            ->where(static function (QueryBuilder $shown) use ($now): void {
                $shown->whereNull('events.canceled_at')->orWhereExists(static function (QueryBuilder $later) use ($now): void {
                    $later->from('event_meetings as later_meetings')->whereColumn('later_meetings.event_id', 'events.id')->where('later_meetings.ends_at', '>', $now);
                });
            });
        if ($filter->categoryId !== null) {
            $category = $this->categories->find($filter->categoryId);
            if ($category === null) {
                return new ListPage([], null);
            }
            self::naming($inner, $category->key);
        }
        if ($filter->courseId !== null) {
            $course = $this->courses->find($filter->courseId);
            if ($course === null) {
                return new ListPage([], null);
            }
            $inner->where('events.course_id', $course->key);
        }
        if ($filter->instructorId !== null) {
            $instructor = $this->people->find($filter->instructorId);
            if ($instructor === null) {
                return new ListPage([], null);
            }
            $inner->whereExists(static function (QueryBuilder $taught) use ($instructor): void {
                $taught->from('event_instructors')->whereColumn('event_instructors.event_id', 'events.id')->where('event_instructors.person_id', $instructor->id);
            });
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
        if ($filter->comingOnly) {
            $inner->whereExists(static function (QueryBuilder $later) use ($now): void {
                $later->from('event_meetings as unended_meetings')->whereColumn('unended_meetings.event_id', 'events.id')->where('unended_meetings.ends_at', '>', $now);
            });
        }
        $inner->groupBy('events.id')->select(['events.id as event_id', $this->connections->connection()->raw('min(event_meetings.starts_at) as first_start')]);

        return $this->paged($inner, $request);
    }

    /**
     * One page of every event, private ones included, by its first meeting, those with none last.
     *
     * @param  ManagedFilter  $filter  The filters.
     * @param  PageRequest  $request  The page of the list asked for.
     * @return ListPage<Event>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function managed(ManagedFilter $filter, PageRequest $request): ListPage|Refusal
    {
        $inner = $this->managedEvents($filter);
        if ($inner === null) {
            return new ListPage([], null);
        }

        return $this->paged($this->firstStarts($inner), $request);
    }

    /**
     * Where an event stands in the admins' list a filter keeps (docs/design.md ADM-1, R526): the events on
     * either side, its place and the total, placed by its own first meeting whether or not the filter
     * keeps it now.
     *
     * @param  ManagedFilter  $filter  The filters.
     * @param  Event  $event  The event.
     * @return Neighbors<Event>
     */
    public function managedNeighbors(ManagedFilter $filter, Event $event): Neighbors
    {
        $inner = $this->managedEvents($filter);
        if ($inner === null) {
            return Neighbors::none();
        }
        $row = $this->firstStarts($this->connections->connection()->table('events')->leftJoin('event_meetings', 'event_meetings.event_id', '=', 'events.id')->where('events.id', $event->id))->first();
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
        foreach ($this->book->byKeys($keys) as $found) {
            $events[$found->id] = $found;
        }

        return $placed->map(static fn (mixed $beside): Event => $events[$beside instanceof \stdClass && is_numeric($beside->event_id ?? null) ? (int) $beside->event_id : 0]);
    }

    /**
     * The query of every event a filter of the admins' list keeps, private ones included, joined to its
     * meetings; null where the filter names a category, a course or an area that is not on file, so that
     * nothing is kept.
     *
     * @param  ManagedFilter  $filter  The filters.
     */
    private function managedEvents(ManagedFilter $filter): ?QueryBuilder
    {
        $inner = $this->connections->connection()->table('events')->leftJoin('event_meetings', 'event_meetings.event_id', '=', 'events.id');
        match ($filter->state) {
            null => null,
            EventState::Draft => $inner->whereNull('events.published_at')->whereNull('events.canceled_at')->where('events.private', false),
            EventState::Published => $inner->whereNotNull('events.published_at')->whereNull('events.canceled_at'),
            EventState::Private => $inner->where('events.private', true)->whereNull('events.canceled_at'),
            EventState::Canceled => $inner->whereNotNull('events.canceled_at'),
        };
        if ($filter->audience !== null) {
            $audience = $filter->audience->value;
            $inner->where(static function (QueryBuilder $forThem) use ($audience): void {
                self::forAudiences($forThem, [$audience]);
            });
        }
        if ($filter->from !== null || $filter->until !== null) {
            $from = $filter->from === null ? null : $this->days->startOf($filter->from)->format(self::MOMENT);
            $until = $filter->until === null ? null : $this->days->startOf(EventDays::daysAfter($filter->until, 1))->format(self::MOMENT);
            $inner->whereExists(static function (QueryBuilder $meetings) use ($from, $until): void {
                $meetings->from('event_meetings as span_meetings')->whereColumn('span_meetings.event_id', 'events.id');
                if ($from !== null) {
                    $meetings->where('span_meetings.starts_at', '>=', $from);
                }
                if ($until !== null) {
                    $meetings->where('span_meetings.starts_at', '<', $until);
                }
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
            $inner->where('events.place_type', EventPlaceType::Area->value)->where('events.area_id', $area->key);
        }
        if ($filter->needsTeacher !== null) {
            $this->needs->narrowEvents($inner, $filter->needsTeacher);
        }

        return $inner;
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
     * @return ListPage<Event>|Refusal A refusal with code `malformed` for a cursor this list did not give.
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

        return new ListPage($this->book->byKeys($keys), $page->nextCursor);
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
     * Keep a query of events to those that are free: a person comes here or just comes, and every price
     * it states is zero. It is the rule {@see EventRules} reads by, in the query: a general event's own
     * prices, stored as that rule leaves them, and a class's its course's, or what it ran at where it keeps
     * that, with nothing to pay where nobody registers, and no nonmember's price for a class for members or
     * a private one.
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
        return $free->where('events.registration', '<>', EventRegistration::Elsewhere->value)
            ->where(static fn (QueryBuilder $either): QueryBuilder => $either
                ->where(static fn (QueryBuilder $general): QueryBuilder => $general
                    ->whereNull('events.course_id')
                    ->whereRaw('COALESCE(events.member_price_amount, -1) = 0')
                    ->whereRaw('COALESCE(events.nonmember_price_amount, 0) = 0')
                    ->whereRaw('COALESCE(events.materials_fee_amount, 0) = 0'))
                ->orWhere(static fn (QueryBuilder $recorded): QueryBuilder => $recorded
                    ->whereNotNull('events.course_id')
                    ->whereNotNull('events.recorded_at')
                    ->where(static fn (QueryBuilder $priced): QueryBuilder => $priced
                        ->where('events.registration', EventRegistration::None->value)
                        ->orWhere(static fn (QueryBuilder $own): QueryBuilder => $own
                            ->whereRaw('COALESCE(events.member_price_amount, -1) = 0')
                            ->whereRaw('COALESCE(events.materials_fee_amount, 0) = 0')
                            ->where(static fn (QueryBuilder $nonmember): QueryBuilder => $nonmember
                                ->whereRaw('COALESCE(events.nonmember_price_amount, 0) = 0')
                                ->orWhere('events.audience', '<>', EventAudience::Everyone->value)
                                ->orWhere('events.private', true)))))
                ->orWhere(static fn (QueryBuilder $class): QueryBuilder => $class
                    ->whereNotNull('events.course_id')
                    ->whereNull('events.recorded_at')
                    ->where(static fn (QueryBuilder $priced): QueryBuilder => $priced
                        ->where('events.registration', EventRegistration::None->value)
                        ->orWhereExists(static fn (QueryBuilder $courses): QueryBuilder => $courses->from('courses')
                            ->whereColumn('courses.id', 'events.course_id')
                            ->whereRaw('COALESCE(courses.member_price_amount, -1) = 0')
                            ->whereRaw('COALESCE(courses.materials_fee_amount, 0) = 0')
                            ->where(static fn (QueryBuilder $nonmember): QueryBuilder => $nonmember
                                ->whereRaw('COALESCE(courses.nonmember_price_amount, 0) = 0')
                                ->orWhere('courses.audience', '<>', EventAudience::Everyone->value)
                                ->orWhere('events.private', true))))));
    }

    /**
     * Whether a filter of the calendar asks about what the short form of an event for members leaves out:
     * its category, course or type, whether it is free, how a person comes, whether the caller holds a
     * registration for it, who teaches it, or whether it needs a teacher.
     *
     * @param  CalendarFilter  $filter  The span and the filters.
     */
    private static function filtersUnseen(CalendarFilter $filter): bool
    {
        return $filter->categoryId !== null || $filter->courseId !== null || $filter->type !== null
            || $filter->registration !== null || $filter->free !== null || $filter->mine || $filter->instructorId !== null
            || $filter->needsTeacher !== null;
    }
}
