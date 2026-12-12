<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\Teaching;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\People\Person;
use App\Services\EventChangeRequests\PendingChangeRequests;
use App\Support\Api\StandardRefusals;
use App\Support\Events\EventsSettings;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who teaches each event (docs/design.md EVT-11, POR-12, CERT-11): the one writer and reader of
 * {@see EventInstructor} rows. An admin who manages events sets them whole, eight at most, and an accepted
 * offer to teach adds one person ({@see self::add()}), each read under the event's lock. A class's
 * instructors come from its course's list: a person named newly who is not on it is refused, and one named
 * already stays without being asked again, so a person taken off the course's list stays on the classes
 * they teach. An event with no course takes any person on record. Whether a person teaches now, and so
 * whether the relationship `instructor` holds, is worked out when it is asked, by one rule
 * ({@see self::counted()}), and stored nowhere.
 */
final readonly class EventInstructors implements Teaching
{
    /** The most people who teach one event. */
    public const int MOST = 8;

    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  EventDays  $days  The moment now.
     * @param  CourseInstructorList  $courseInstructors  Who is on a course's list of instructors.
     * @param  CourseRepository  $courses  The course's name, for a refusal.
     * @param  PendingChangeRequests  $changeRequests  Withdraws the request of a person taken off.
     * @param  SettingsReader  $settings  How many days after a class's last meeting its instructors' reach ends.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventDays $days,
        private CourseInstructorList $courseInstructors,
        private CourseRepository $courses,
        private PendingChangeRequests $changeRequests,
        private SettingsReader $settings,
    ) {}

    /**
     * Set who teaches an event, whole: each person named is given a row, each other's row is removed, and a
     * setting that changes nothing writes nothing. Each change is in the audit trail. A request to move or
     * cancel the class that a person taken off asked, and that waits, is withdrawn with it (EVT-11), and
     * nothing is sent for it.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  Who teaches it from now, each once, eight at most, in the order sent.
     * @return true|Refusal A refusal with code `invalidArgument` naming `personIds` for more than eight people,
     *                      `eventCanceled` for a canceled event, or
     *                      `notCourseInstructor` naming `personIds.N` for each person named newly on a class
     *                      who is not on its course's list of instructors.
     */
    public function set(Event $event, array $people): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $people): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                return EventRepository::canceled();
            }
            $wanted = array_values(array_unique(array_map(static fn (Person $person): int => $person->id, $people)));
            if (count($wanted) > self::MOST) {
                return StandardRefusals::invalidArgument(['personIds' => 'An event has at most '.self::MOST.' instructors.'], 'More than '.self::MOST.' people were named.');
            }
            $rows = EventInstructor::query()->where('event_id', $locked->id)->orderBy('id')->get()->all();
            $had = array_values(array_map(static fn (EventInstructor $row): int => $row->person_id, $rows));
            // Asked before anything is written, so a refusal leaves the event as it was.
            $refused = $this->notOnCourseList($locked, $people, $had);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            $off = [];
            foreach ($rows as $row) {
                if (! in_array($row->person_id, $wanted, true)) {
                    $row->delete();
                    $off[] = $row->person_id;
                }
            }
            $this->changeRequests->withdrawAskedBy($locked, $off);
            foreach ($wanted as $key) {
                if (! in_array($key, $had, true)) {
                    (new EventInstructor(['event_id' => $locked->id, 'person_id' => $key]))->save();
                }
            }

            return true;
        });
    }

    /**
     * Add one person to who teaches an event, beside those who teach it already, read under the event's
     * lock, so an addition and a setting made at the same moment each keep what the other wrote. Every
     * bound of {@see self::set()} holds: a person already on it is answered as added and nothing is
     * written, one named newly on a class must be on its course's list, eight at most, and a canceled event
     * is refused. Nobody is taken off, so no waiting request is withdrawn.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who is added.
     * @return true|Refusal A refusal with code `invalidArgument` naming `personIds` where eight teach it already,
     *                      `eventCanceled` for a canceled event, or `notCourseInstructor` naming
     *                      `personIds.0` for a person not on the class's course's list of instructors.
     */
    public function add(Event $event, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $person): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                return EventRepository::canceled();
            }
            $had = array_values(array_map(intval(...), EventInstructor::query()->where('event_id', $locked->id)->pluck('person_id')->all()));
            if (in_array($person->id, $had, true)) {
                return true;
            }
            if (count($had) >= self::MOST) {
                return StandardRefusals::invalidArgument(['personIds' => 'An event has at most '.self::MOST.' instructors.'], 'More than '.self::MOST.' people would teach it.');
            }
            $refused = $this->notOnCourseList($locked, [$person], $had);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            (new EventInstructor(['event_id' => $locked->id, 'person_id' => $person->id]))->save();

            return true;
        });
    }

    /**
     * Who the repeats of an event are taught by (EVT-15): those who teach it, and of a class only those
     * still on its course's list of instructors, since each repeat names them newly. Read in the open
     * transaction, under the event's lock its caller holds.
     *
     * @param  Event  $event  The event repeated.
     * @return list<int> The people's row keys, in the order they were named on it; empty for none.
     */
    public function carriedToRepeats(Event $event): array
    {
        $had = array_values(array_map(intval(...), EventInstructor::query()->where('event_id', $event->id)->orderBy('id')->pluck('person_id')->all()));
        if ($event->course_id === null || $had === []) {
            return $had;
        }
        $on = $this->courseInstructors->listInstructors($event->course_id, $had);

        return array_values(array_filter($had, static fn (int $key): bool => in_array($key, $on, true)));
    }

    /**
     * Name people on events just made, in the open transaction: for the repeats of an event, with those
     * {@see self::carriedToRepeats()} gave. Each row is in the audit trail.
     *
     * @param  list<Event>  $events  The events made, none taught by anyone yet.
     * @param  list<int>  $personKeys  The people's row keys, each once.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function nameOnNew(array $events, array $personKeys): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('People are named on new events inside a transaction.');
        }
        foreach ($events as $event) {
            foreach ($personKeys as $key) {
                (new EventInstructor(['event_id' => $event->id, 'person_id' => $key]))->save();
            }
        }
    }

    /**
     * The refusal of the people named newly on a class who are not on its course's list; null where there
     * are none, or where the event has no course.
     *
     * @param  Event  $event  The event, locked.
     * @param  list<Person>  $people  Who is named, in the order sent.
     * @param  list<int>  $had  The row keys of those named on it already, who are not asked again.
     */
    private function notOnCourseList(Event $event, array $people, array $had): ?Refusal
    {
        if ($event->course_id === null) {
            return null;
        }
        $new = array_values(array_filter($people, static fn (Person $person): bool => ! in_array($person->id, $had, true)));
        if ($new === []) {
            return null;
        }
        $on = $this->courseInstructors->listInstructors($event->course_id, array_map(static fn (Person $person): int => $person->id, $new));
        $course = $this->courses->getByKeys([$event->course_id])[$event->course_id] ?? throw new \LogicException('A class names a course on record.');
        $fields = [];
        $names = [];
        foreach ($people as $index => $person) {
            if (! in_array($person->id, $had, true) && ! in_array($person->id, $on, true)) {
                $fields["personIds.{$index}"] = "Not an instructor of {$course->name}.";
                $names[] = $person->display_name;
            }
        }
        if ($names === []) {
            return null;
        }
        $last = array_pop($names);
        $message = $names === [] ? "{$last} is not an instructor of {$course->name}." : implode(', ', $names)." and {$last} are not instructors of {$course->name}.";

        return new Refusal(RefusalCode::NotCourseInstructor, $message, 'A person named newly is not on the list of instructors of the class\'s course.', $fields);
    }

    /**
     * Who teaches each of some events, by name, read in two statements for all of them.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<Person>> By the events' row keys; an empty list for one nobody teaches.
     */
    public function of(array $events): array
    {
        $taught = [];
        foreach ($events as $event) {
            $taught[$event->id] = [];
        }
        if ($taught === []) {
            return [];
        }
        $rows = EventInstructor::query()->whereIn('event_id', array_keys($taught))->get()->all();
        if ($rows === []) {
            return $taught;
        }
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_map(static fn (EventInstructor $row): int => $row->person_id, $rows))))->orderBy('display_name')->orderBy('id')->get()->all() as $person) {
            $people[$person->id] = $person;
        }
        $byPerson = [];
        foreach ($rows as $row) {
            $byPerson[$row->event_id][] = $row->person_id;
        }
        foreach ($byPerson as $eventKey => $keys) {
            $taught[$eventKey] = array_values(array_filter($people, static fn (Person $person): bool => in_array($person->id, $keys, true)));
        }

        return $taught;
    }

    /**
     * The people named to teach a class of some courses, by the rule {@see namedOnClassesAt()} states. Read in one
     * statement.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The people's row keys, each once.
     */
    public function namedOnClassesOf(array $courseKeys, \DateTimeImmutable $at): array
    {
        if ($courseKeys === []) {
            return [];
        }
        $query = $this->namedOnClassesAt($at)->whereIn('events.course_id', $courseKeys);

        return array_values(array_map(intval(...), $query->distinct()->orderBy('event_instructors.person_id')->pluck('event_instructors.person_id')->all()));
    }

    /**
     * The courses a person is named to teach a class of, by the rule {@see namedOnClassesAt()} states. Read in one
     * statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string> The courses' public ids, each once.
     */
    public function coursesNamedOnAt(int $personKey, \DateTimeImmutable $at): array
    {
        $query = $this->namedOnClassesAt($at)->join('courses', 'courses.id', '=', 'events.course_id')
            ->where('event_instructors.person_id', $personKey);

        return array_values(array_map(strval(...), $query->distinct()->pluck('courses.public_id')->all()));
    }

    /**
     * The one rule of who is named to teach a class of a course at a moment: named on a class that is not
     * canceled by then, a draft as well as one published, as the registrations part reads its registrants,
     * whatever its meetings and its attendance. It is not the rule of who teaches now ({@see self::counted()}),
     * since what a class's instructors read with it does not end with the class.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function namedOnClassesAt(\DateTimeImmutable $at): QueryBuilder
    {
        $when = CarbonImmutable::instance($at)->utc()->format(self::MOMENT);

        return $this->connections->connection()->table('event_instructors')
            ->join('events', 'events.id', '=', 'event_instructors.event_id')
            ->whereNotNull('events.course_id')
            ->where(static function (QueryBuilder $query) use ($when): void {
                $query->whereNull('events.canceled_at')->orWhere('events.canceled_at', '>', $when);
            });
    }

    /**
     * The events whose list of instructors names a person, whatever each event's state, in one statement:
     * not the rule of who teaches now ({@see self::counted()}), so a class whose attendance is submitted is
     * among them, and its reader filters the rest.
     *
     * @param  Person  $person  The person.
     * @return list<int> The events' row keys, each once.
     */
    public function taughtEventKeys(Person $person): array
    {
        return array_values(array_map(intval(...), EventInstructor::query()->where('person_id', $person->id)->distinct()->pluck('event_id')->all()));
    }

    /**
     * Which of some events a person teaches now, as {@see self::listTaught()} answers it.
     *
     * @param  Person  $person  The person.
     * @param  list<Event>  $events  The events.
     * @return list<int> The row keys of those they teach.
     */
    public function taughtBy(Person $person, array $events): array
    {
        return $this->listTaught($person->id, array_map(static fn (Event $event): int => $event->id, $events));
    }

    /**
     * Which of some events a person teaches now, in one statement for all of them, by the one rule
     * {@see self::counted()} states: that of the relationship `instructor`, which {@see self::isEventInstructor()}
     * asks of one event, so a person taken off a class, or a class done with, is reached no more at once.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return list<int> The row keys of those they teach.
     */
    #[\Override]
    public function listTaught(int $personKey, array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), $this->counted($personKey)->whereIn('events.id', $eventKeys)->pluck('events.id')->all()));
    }

    /**
     * The classes a person teaches now, as {@see self::counted()} states them, of one course or of any.
     *
     * @param  int  $personKey  The person's row key.
     * @param  ?int  $courseKey  Only the classes of this course; null for the classes of any course.
     */
    #[\Override]
    public function queryClassesTaughtNow(int $personKey, ?int $courseKey = null): QueryBuilder
    {
        $query = $this->counted($personKey)->select('events.id');

        return $courseKey === null ? $query->whereNotNull('events.course_id') : $query->where('events.course_id', $courseKey);
    }

    /**
     * Whether a person teaches one event now, as {@see self::listTaught()} answers it.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $eventKey  The event's row key.
     */
    #[\Override]
    public function isEventInstructor(int $personKey, int $eventKey): bool
    {
        return $this->listTaught($personKey, [$eventKey]) !== [];
    }

    /**
     * Whether a person is named an instructor of a class now, whatever became of it (PAY-74): an event that teaches
     * a course, canceled, done with or not; one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $eventKey  The event's row key.
     */
    #[\Override]
    public function isNamedInstructor(int $personKey, int $eventKey): bool
    {
        return EventInstructor::query()->where('person_id', $personKey)->where('event_id', $eventKey)
            ->whereIn('event_id', Event::query()->whereKey($eventKey)->whereNotNull('course_id')->select('id'))->exists();
    }

    /**
     * Whether a person may write and read the messages about the registrations of a class now (EVT-46): named
     * on it, as {@see namedOnClassesAt()} reads it now, and its time for messages not passed
     * ({@see messagesEndAt()}); a class with no meeting yet has not reached its end. One statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $eventKey  The event's row key.
     */
    #[\Override]
    public function canMessage(int $personKey, int $eventKey): bool
    {
        $at = CarbonImmutable::instance($this->days->now());
        $endedAfter = CarbonImmutable::instance($this->days->movedByDays($at, -$this->messageDaysAfterEnd()))->utc()->format(self::MOMENT);

        return $this->namedOnClassesAt($at)
            ->where('event_instructors.person_id', $personKey)
            ->where('events.id', $eventKey)
            ->where(static function (QueryBuilder $open) use ($endedAfter): void {
                $open->whereExists(static function (QueryBuilder $meetings) use ($endedAfter): void {
                    $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')->where('event_meetings.ends_at', '>', $endedAfter);
                })->orWhereNotExists(static function (QueryBuilder $meetings): void {
                    $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id');
                });
            })
            ->exists();
    }

    /**
     * The moment messages about a class's registrations end (EVT-46): the organization's number of days after
     * its last meeting ends, on the organization's calendar.
     *
     * @param  \DateTimeInterface  $lastEnd  When its last meeting ends.
     */
    public function messagesEndAt(\DateTimeInterface $lastEnd): \DateTimeImmutable
    {
        return $this->days->movedByDays($lastEnd, $this->messageDaysAfterEnd());
    }

    /**
     * Whether the person teaches an event that counts now, by the one rule {@see self::counted()} states.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isInstructor(Person $person): bool
    {
        return $this->counted($person->id)->exists();
    }

    /**
     * The moment the instructors' reach over a class whose attendance is not submitted ends (EVT-11): the
     * organization's number of days after its last meeting ends, on the organization's calendar.
     *
     * @param  \DateTimeInterface  $lastEnd  When its last meeting ends.
     */
    public function getAuthorizationEndsAt(\DateTimeInterface $lastEnd): \DateTimeImmutable
    {
        return $this->days->movedByDays($lastEnd, $this->daysAfterEnd());
    }

    /**
     * The events a person teaches that count now, as one rule for the menu's Teaching and the relationship
     * `instructor` alike: they are an instructor of it, it is published, or private, which is never
     * published and counts as any other event does, it is not canceled, it takes registrations here, and it
     * has a meeting yet to end, or its attendance is not submitted and the organization's number of days
     * have not passed since its last meeting ended ({@see self::getAuthorizationEndsAt()}). From then on its
     * instructors reach it no more, as once its attendance is submitted, and an admin who manages events
     * takes and submits it.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function counted(int $personKey): QueryBuilder
    {
        $at = CarbonImmutable::instance($this->days->now());
        $now = $at->format(self::MOMENT);
        $endedAfter = CarbonImmutable::instance($this->days->movedByDays($at, -$this->daysAfterEnd()))->utc()->format(self::MOMENT);

        return $this->connections->connection()->table('event_instructors')
            ->join('events', 'events.id', '=', 'event_instructors.event_id')
            ->where('event_instructors.person_id', $personKey)
            // A private event is never published, and counts as any other does; a draft counts for nothing.
            ->where(static function (QueryBuilder $shown): void {
                $shown->whereNotNull('events.published_at')->orWhere('events.private', true);
            })
            ->whereNull('events.canceled_at')
            // An event nobody registers for here has no roster to take, so it counts for nothing.
            ->where('events.registration', EventRegistration::Here->value)
            ->where(static function (QueryBuilder $counts) use ($now, $endedAfter): void {
                $counts->whereExists(static function (QueryBuilder $meetings) use ($now): void {
                    $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')->where('event_meetings.ends_at', '>', $now);
                })->orWhere(static function (QueryBuilder $open) use ($endedAfter): void {
                    // Its last meeting ended fewer than the organization's days ago, or it has none yet.
                    $open->whereNull('events.attendance_submitted_at')->where(static function (QueryBuilder $recent) use ($endedAfter): void {
                        $recent->whereExists(static function (QueryBuilder $meetings) use ($endedAfter): void {
                            $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')->where('event_meetings.ends_at', '>', $endedAfter);
                        })->orWhereNotExists(static function (QueryBuilder $meetings): void {
                            $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id');
                        });
                    });
                });
            });
    }

    /**
     * How many days after a class's last meeting ends messages about its registrations may be written, 1 at least.
     */
    private function messageDaysAfterEnd(): int
    {
        return max(1, $this->settings->integer(RegistrationSettings::MESSAGE_DAYS_AFTER_END));
    }

    /**
     * How many days after a class's last meeting ends its instructors' reach ends, 1 at least.
     */
    private function daysAfterEnd(): int
    {
        return max(1, $this->settings->integer(EventsSettings::INSTRUCTOR_DAYS_AFTER_END));
    }
}
