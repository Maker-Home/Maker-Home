<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\CourseRepository;
use App\Contracts\RateLimits\MadeLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Events\EventPlaceType;
use App\Http\Resources\Reference;
use App\Jobs\Events\SendClassScheduledNotice;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\Events\ClassSchedulingRefused;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventTimesInput;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An instructor of a course schedules a class of it themselves, from the member's side (docs/design.md
 * EVT-11, POR-12, EVT-1, EVT-25, CERT-11). Whether the caller may is the permission function's, through
 * the relationship `courseInstructor`; this is what follows.
 *
 * What the form needs: the courses the person may schedule ({@see CourseInstructorList::listSchedulableCourses()}), each
 * with its length where the course states one, and the areas a class may be held in.
 *
 * Scheduling makes the class as an admin's making of a class of that course does ({@see EventRepository::create()}),
 * everything of the course's taken from the course and nothing else stated: no price, seats, audience or
 * terms of its own. It is held in the areas named, at the start and end sent; a double booking of the area is
 * answered `areaClash` until the caller says to save it anyway, as for anyone who schedules. The caller is
 * its one instructor ({@see EventInstructors::set()}), and it is published in the same transaction as an
 * admin's publishing does it ({@see EventRepository::publish()}), with the hook that follows. A refusal part way
 * undoes the whole call ({@see ClassSchedulingRefused}). The events role is told by a job pushed in that
 * transaction ({@see ClassScheduledNotice}). Each write is audited with the caller as who did it, as the
 * request's actor is. Nothing here moves or cancels a class.
 *
 * What an instructor schedules is bounded, since a class opens doors and tools to the people registered
 * for as long as it lasts (EVT-34): the course's length stands where it states one, so an end sent must
 * be the start and that length; otherwise a class is at most {@see LONGEST_SECONDS} long; and it starts at
 * most {@see MOST_DAYS_AHEAD} days ahead. How many a
 * person schedules in a day is the rate limit class `classScheduling`, which counts each class made, in
 * the transaction that makes it and once that commits ({@see MadeLimit}): a call refused for any reason
 * costs nothing. An admin's making of a class is bounded by none of it.
 */
final readonly class ClassScheduling
{
    /** The longest a class an instructor schedules is, in seconds, where its course states no length. */
    public const int LONGEST_SECONDS = 43_200;

    /** The most days ahead a class an instructor schedules starts. */
    public const int MOST_DAYS_AHEAD = 365;

    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction scheduling runs in. Its default connection is asked at each call.
     * @param  EventRepository  $events  Makes and publishes the class.
     * @param  EventInstructors  $instructors  Names its instructor.
     * @param  CourseInstructorList  $courseInstructors  The courses a person may schedule.
     * @param  CourseRepository  $courses  Each course's name and length.
     * @param  AreaRepository  $areas  The areas a class may be held in.
     * @param  EventDays  $days  The moment now.
     * @param  Dispatcher  $jobs  Pushes the notice to the events role.
     * @param  MadeLimit  $made  Counts each class made against the person's number a day.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventRepository $events,
        private EventInstructors $instructors,
        private CourseInstructorList $courseInstructors,
        private CourseRepository $courses,
        private AreaRepository $areas,
        private EventDays $days,
        private Dispatcher $jobs,
        private MadeLimit $made,
    ) {}

    /**
     * The courses a person may schedule, by name; none for a person on no course's list.
     *
     * @param  Person  $person  The person.
     * @return list<CourseDetails>
     */
    public function coursesOf(Person $person): array
    {
        $keys = $this->courseInstructors->listSchedulableCourses($person->id);
        if ($keys === []) {
            return [];
        }
        $found = $this->courses->getByKeys($keys);

        return array_values(array_filter(array_map(static fn (int $key): ?CourseDetails => $found[$key] ?? null, $keys)));
    }

    /**
     * The areas a class may be held in, by name; none for a person who may schedule no course, who is
     * offered nothing to hold one in.
     *
     * @param  list<CourseDetails>  $courses  The courses the person may schedule.
     * @return list<Reference>
     */
    public function areasFor(array $courses): array
    {
        return $courses === [] ? [] : $this->areas->listAllOffered();
    }

    /**
     * Schedule a class of a course, published at once, with the instructor as its one instructor.
     *
     * @param  Person  $instructor  Who schedules it, on the course's list of instructors.
     * @param  Course  $course  The course.
     * @param  EventTimesInput  $times  Its start, its end where the course states no length, and the areas it books.
     * @param  bool  $allowDoubleBooking  Whether it is saved all the same at a time an area it names is held.
     * @param  ?\Closure(): bool  $readsEveryEvent  Whether the instructor may read every event, asked only of a double booking with a draft or a private event, whose title is then named; null to name every event.
     * @return Event|Refusal A refusal: `invalidArgument` naming `startsAt` for a start before now, or more
     *                       than a year ahead, and naming `endsAt` for an end sent where the course states
     *                       another length, or a class longer than twelve hours where it states none; or
     *                       what {@see EventRepository::create()} refuses of a class (`unknownReference` naming
     *                       `courseId` for a retired course, or an `areaId` for an area not on record or
     *                       retired; `invalidArgument` for an end left out with no length to take it from,
     *                       no area named, or a part outside the class; `areaClash`); `eventIncomplete`
     *                       where the course lacks what publishing needs; or `notCourseInstructor` for a
     *                       caller taken off the list meanwhile.
     */
    public function schedule(Person $instructor, Course $course, EventTimesInput $times, bool $allowDoubleBooking, ?\Closure $readsEveryEvent = null): Event|Refusal
    {
        $early = $this->outOfBounds($course->id, $times);
        if ($early !== null) {
            return $early;
        }
        try {
            return $this->connections->connection()->transaction(function () use ($instructor, $course, $times, $allowDoubleBooking, $readsEveryEvent): Event|Refusal {
                $event = $this->events->create(new EventInput(['courseId'], courseId: $course->public_id), null, new EventPlaceInput(EventPlaceType::Area), $times, $allowDoubleBooking, $readsEveryEvent);
                if ($event instanceof Refusal) {
                    return $event;
                }
                $named = $this->instructors->set($event, [$instructor]);
                if ($named instanceof Refusal) {
                    throw new ClassSchedulingRefused($named);
                }
                $published = $this->events->publish($event);
                if ($published instanceof Refusal) {
                    throw new ClassSchedulingRefused($published);
                }
                $this->jobs->dispatch(new SendClassScheduledNotice($published->public_id, $instructor->public_id));
                $this->made->countMade(RateLimitClass::ClassScheduling, $instructor->publicId());

                return $published;
            });
        } catch (ClassSchedulingRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * The refusal of times past what an instructor may schedule, naming the field at fault; null where they
     * are within it: a start before now, or one past {@see beyondBounds()}. Scheduling a class asks it, and
     * so does an instructor's request to move one, which keeps the start the class has already without
     * asking that it be later than now.
     *
     * @param  ?int  $courseKey  The row key of the class's course; null for an event of none, which states no length.
     * @param  EventTimesInput  $times  The start, the end where sent, and the areas.
     * @param  bool  $startKept  Whether the start is the one the class has already, which may lie in the past.
     */
    public function outOfBounds(?int $courseKey, EventTimesInput $times, bool $startKept = false): ?Refusal
    {
        $now = $this->days->now();
        if (! $startKept && $times->startsAt <= $now) {
            return StandardRefusals::invalidArgument(['startsAt' => 'The start time must be in the future.'], 'The class starts before now.');
        }

        return self::beyondBounds($times, $courseKey === null ? null : $this->courses->getByKeys([$courseKey])[$courseKey] ?? null, $now);
    }

    /**
     * The refusal of times past what an instructor may schedule, naming its field; null where they are
     * within it: an end sent where the course states a length that is not the start and that length, a
     * class longer than {@see LONGEST_SECONDS} where it states none, or a start more than
     * {@see MOST_DAYS_AHEAD} days ahead. An end that is the start and the course's length is taken, as one
     * left out is, so a form that could not know to leave it out is refused only where it is wrong.
     *
     * @param  EventTimesInput  $times  The start, the end where sent, and the areas.
     * @param  ?CourseDetails  $course  The class's course, whose length stands where it states one; null for none.
     * @param  \DateTimeImmutable  $now  The moment now.
     */
    private static function beyondBounds(EventTimesInput $times, ?CourseDetails $course, \DateTimeImmutable $now): ?Refusal
    {
        $latest = $now->modify('+'.self::MOST_DAYS_AHEAD.' days');
        $lengthSeconds = $course?->lengthSeconds;
        if ($times->startsAt > $latest) {
            return StandardRefusals::invalidArgument(['startsAt' => 'A class you schedule starts at most a year ahead.'], 'The class starts more than '.self::MOST_DAYS_AHEAD.' days ahead.');
        }
        $seconds = $times->endsAt === null ? null : $times->endsAt->getTimestamp() - $times->startsAt->getTimestamp();
        if ($seconds !== null && $course !== null && $lengthSeconds !== null && $seconds !== $lengthSeconds) {
            return StandardRefusals::invalidArgument(['endsAt' => "A class of {$course->name} is ".self::lengthWords($lengthSeconds).' long.'], 'The course states a length, and the end sent is not the start and that length.');
        }
        if ($seconds !== null && $seconds > self::LONGEST_SECONDS) {
            return StandardRefusals::invalidArgument(['endsAt' => 'A class you schedule is at most twelve hours long.'], 'The class is longer than '.self::LONGEST_SECONDS.' seconds.');
        }

        return null;
    }

    /**
     * A length in hours and minutes, as a person reads it: "3 hours", "1 hour 30 minutes".
     *
     * @param  int  $seconds  The length.
     */
    private static function lengthWords(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours.($hours === 1 ? ' hour' : ' hours');
        }
        if ($minutes > 0 || $parts === []) {
            $parts[] = $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return implode(' ', $parts);
    }
}
