<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Courses\CourseInclude;
use App\Enums\Events\EventState;
use App\Http\Resources\Calendar\CalendarEventList;
use App\Models\Courses\Course;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Events\CalendarFilter;
use App\Support\Refusal;

/**
 * A course's coming classes as an include of its read (docs/design.md API-25, R577, EVT-1): the first page of its
 * events from today on, in every state, the soonest first, twenty to a page, which listCourseEvents goes on from.
 * Both build their page here, so a page and its cursor are the same wherever they are read. Each class is
 * answered as the calendar answers it to a caller who reads every event.
 */
final readonly class CourseEventsInclude implements RecordInclude
{
    /** How many classes the include holds, as the course's page shows its coming classes. */
    public const int SIZE = 20;

    /** The most statements a page is read in, its total included. */
    private const int STATEMENTS = 130;

    /**
     * @param  EventLists  $lists  The calendar.
     * @param  EventResources  $resources  The answer for each.
     * @param  EventAudiences  $audiences  Who the caller is to the calendar, and the stamp of a use where a draft or a private event is given.
     * @param  PersonRepository  $people  The person signed in.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     */
    public function __construct(
        private EventLists $lists,
        private EventResources $resources,
        private EventAudiences $audiences,
        private PersonRepository $people,
        private MembershipDays $days,
    ) {}

    /**
     * One page of the course's classes from today on, the soonest first.
     *
     * @param  Course  $course  The course.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling, who reads every event.
     * @param  bool  $stamped  Whether the use of what gives a draft or a private event is stamped (PRM-8), as the list does; the include reads and never writes.
     * @return CalendarEventList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Course $course, PageRequest $page, Caller $caller, bool $stamped = false): CalendarEventList|Refusal
    {
        $everyEvent = $this->audiences->readsEveryEvent($caller);
        $filter = new CalendarFilter(from: $this->days->today(), until: null, courseId: $course->publicId()->value, states: $everyEvent ? EventState::cases() : []);
        $viewer = $this->audiences->viewerOf($caller);
        $found = $this->lists->calendar($filter, $viewer->isMember(), $page, [], $everyEvent);
        if ($found instanceof Refusal) {
            return $found;
        }
        if ($everyEvent && $stamped) {
            $this->audiences->stampWhereHidden($caller, $found->items);
        }
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);

        return new CalendarEventList($this->resources->calendar($found->items, $viewer, $person, asking: $caller, everyEvent: $everyEvent), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: events.
     */
    #[\Override]
    public function name(): CourseInclude
    {
        return CourseInclude::Events;
    }

    /**
     * The list's own permission: reading every event.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: the list names no private class of a person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page, and each fact its events name (their meetings, course, categories, prices, instructors and seats), read once for the page at each step that names it, however many events it holds. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listCourseEvents';
    }

    /**
     * 20, as the page that draws them shows a page of them.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page, with the list's total.
     *
     * @param  object  $record  The course, a {@see Course}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a course.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): CalendarEventList|Refusal
    {
        if (! $record instanceof Course) {
            throw new \LogicException('The events are an include of a course.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
