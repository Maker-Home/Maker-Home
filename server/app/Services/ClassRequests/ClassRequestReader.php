<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Enums\ClassRequests\ClassRequestStatus;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Events\EventDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Class requests as they stand (docs/design.md EVT-17): one by its id, a person's open one for a course,
 * how many open suggestions a person has, the class of a course that is coming, and the pages of a list.
 * A coming class is a published class of the course, not canceled and not private, whose first meeting
 * has not started. It writes nothing.
 */
final readonly class ClassRequestReader
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  EventDays  $days  The time now.
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(
        private EventDays $days,
        private CursorPager $pager,
    ) {}

    /**
     * A request by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?ClassRequest
    {
        return ClassRequest::query()->where('public_id', $publicId)->first();
    }

    /**
     * The open request a person has for a course; null for none.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $courseKey  The course's row key.
     */
    public function openFor(int $personKey, int $courseKey): ?ClassRequest
    {
        return ClassRequest::query()->where('person_id', $personKey)->where('course_id', $courseKey)->whereNull('ended_at')->first();
    }

    /**
     * The open request a person has for each of some courses, in one statement; a course they have none
     * for is left out.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, ClassRequest> By the courses' row keys.
     */
    public function openForCourses(int $personKey, array $courseKeys): array
    {
        if ($courseKeys === []) {
            return [];
        }
        $found = [];
        foreach (ClassRequest::query()->where('person_id', $personKey)->whereIn('course_id', $courseKeys)->whereNull('ended_at')->get() as $request) {
            $found[(int) $request->course_id] = $request;
        }

        return $found;
    }

    /**
     * How many open suggestions a person has that are not yet put under a course.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function openSuggestionCount(int $personKey): int
    {
        return ClassRequest::query()->where('person_id', $personKey)->whereNull('course_id')->whereNull('ended_at')->count();
    }

    /**
     * Whether a person has ever suggested a class of a name.
     *
     * @param  int  $personKey  The person's row key.
     * @param  string  $name  The name, as typed.
     */
    public function hasSuggested(int $personKey, string $name): bool
    {
        return ClassRequest::query()->where('person_id', $personKey)->where('suggested_name', $name)->exists();
    }

    /**
     * The coming class of a course that starts first; null for none.
     *
     * @param  int  $courseKey  The course's row key.
     */
    public function comingClassOf(int $courseKey): ?Event
    {
        return $this->comingClassesOf([$courseKey])[$courseKey] ?? null;
    }

    /**
     * The coming class of each of some courses that starts first, in one statement; a course with none is
     * left out.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, Event> By the courses' row keys.
     */
    public function comingClassesOf(array $courseKeys): array
    {
        if ($courseKeys === []) {
            return [];
        }
        $found = [];
        foreach ($this->comingClasses()->whereIn('events.course_id', $courseKeys)->selectRaw('distinct on (events.course_id) events.*')
            ->orderBy('events.course_id')->orderBy('first_meetings.first_start')->orderBy('events.id')->get() as $event) {
            $found[(int) $event->course_id] = $event;
        }

        return $found;
    }

    /**
     * The coming classes, as a query a list of courses can also ask whether one exists in: published
     * classes of a course, not canceled and not private, whose first meeting has not started.
     *
     * @return Builder<Event>
     */
    public function comingClasses(): Builder
    {
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        $starts = EventMeeting::query()->selectRaw('event_id, min(starts_at) as first_start')->groupBy('event_id');

        return Event::query()->whereNotNull('events.course_id')->whereNotNull('events.published_at')->whereNull('events.canceled_at')->where('events.private', false)
            ->joinSub($starts, 'first_meetings', 'first_meetings.event_id', '=', 'events.id')
            ->where('first_meetings.first_start', '>', $now);
    }

    /**
     * The started classes, as a query a list of courses can also read the last of: published classes of
     * a course, not canceled and not private, whose first meeting has started, each with that start as
     * `first_meetings.first_start` (EVT-17).
     *
     * @return Builder<Event>
     */
    public function startedClasses(): Builder
    {
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        $starts = EventMeeting::query()->selectRaw('event_id, min(starts_at) as first_start')->groupBy('event_id');

        return Event::query()->whereNotNull('events.course_id')->whereNotNull('events.published_at')->whereNull('events.canceled_at')->where('events.private', false)
            ->joinSub($starts, 'first_meetings', 'first_meetings.event_id', '=', 'events.id')
            ->where('first_meetings.first_start', '<=', $now);
    }

    /**
     * Whether an event is a coming class: published, not canceled, not private, a class of a course, and
     * not started.
     *
     * @param  Event  $event  The event.
     */
    public function isComingClass(Event $event): bool
    {
        if ($event->course_id === null || $event->published_at === null || $event->canceled_at !== null || $event->private) {
            return false;
        }
        $meetings = EventMeeting::query()->where('event_id', $event->id);

        return (clone $meetings)->exists() && ! $meetings->where('starts_at', '<=', $this->days->now()->format(self::MOMENT_FORMAT))->exists();
    }

    /**
     * The open requests for a course, oldest first.
     *
     * @param  int  $courseKey  The course's row key.
     * @return list<ClassRequest>
     */
    public function openForCourse(int $courseKey): array
    {
        return array_values(ClassRequest::query()->where('course_id', $courseKey)->whereNull('ended_at')->orderBy('id')->get()->all());
    }

    /**
     * The requests a class's publishing ended, oldest first.
     *
     * @param  Event  $event  The class.
     * @return list<ClassRequest>
     */
    public function scheduledBy(Event $event): array
    {
        return array_values(ClassRequest::query()->where('event_id', $event->id)->orderBy('id')->get()->all());
    }

    /**
     * One page of a person's requests, or of everyone's, newest first.
     *
     * @param  ?Person  $person  The person; null for everyone's.
     * @param  ?int  $courseKey  Only requests for this course; null for any.
     * @param  ?ClassRequestStatus  $status  Only requests of this status; null for any.
     * @param  ?bool  $suggestion  Only suggestions, or only asks for a course; null for both.
     * @param  PageRequest  $page  The page.
     * @param  ?list<int>  $areaKeys  Only the suggestions that name one of these areas, for a steward; null for every request.
     * @return Page<ClassRequest>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?int $courseKey, ?ClassRequestStatus $status, ?bool $suggestion, PageRequest $page, ?array $areaKeys = null): Page|Refusal
    {
        $query = ClassRequest::query()->orderByDesc('id');
        if ($areaKeys !== null) {
            $query->whereIn('area_id', $areaKeys === [] ? [0] : $areaKeys);
        }
        if ($person !== null) {
            $query->where('person_id', $person->id);
        }
        if ($courseKey !== null) {
            $query->where('course_id', $courseKey);
        }
        match ($status) {
            null => null,
            ClassRequestStatus::Open => $query->whereNull('ended_at'),
            default => $query->where('ended_as', $status->value),
        };
        match ($suggestion) {
            null => null,
            true => $query->whereNotNull('suggested_name'),
            false => $query->whereNull('suggested_name'),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<ClassRequest>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
