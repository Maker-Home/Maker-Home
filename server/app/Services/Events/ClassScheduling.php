<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\CourseInstructorList;
use App\Enums\Events\EventPlaceType;
use App\Http\Resources\Areas\AreaSummary;
use App\Jobs\Events\SendClassScheduledNotice;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\EventGround\CourseFacts;
use App\Support\Events\ClassSchedulingRefused;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * An instructor of a course schedules a class of it themselves, from the member's side (docs/design.md
 * EVT-11, POR-12, EVT-1, EVT-25, CERT-11). Whether the caller may is the permission function's, through
 * the relationship `courseInstructor`; this is what follows.
 *
 * What the form needs: the courses the person may schedule ({@see CourseInstructorList::taughtBy()}), each
 * with the length of a meeting of it where the course states one, and the areas a class may be held in.
 *
 * Scheduling makes the class as an admin's making of a class of that course does ({@see EventBook::create()}),
 * everything of the course's taken from the course and nothing else stated: no price, seats, audience or
 * terms of its own. It is held in the area named, with the meetings sent; a double booking of the area is
 * answered `areaClash` until the caller says to save it anyway, as for anyone who schedules. The caller is
 * its one instructor ({@see EventInstructors::set()}), and it is published in the same transaction as an
 * admin's publishing does it ({@see EventBook::publish()}), with the hook that follows. A refusal part way
 * undoes the whole call ({@see ClassSchedulingRefused}). The events role is told by a job pushed in that
 * transaction ({@see ClassScheduledNotice}). Each write is audited with the caller as who did it, as the
 * request's actor is. Nothing here moves or cancels a class.
 */
final readonly class ClassScheduling
{
    /**
     * @param  ConnectionInterface  $database  The one transaction scheduling runs in.
     * @param  EventBook  $events  Makes and publishes the class.
     * @param  EventInstructors  $instructors  Names its instructor.
     * @param  CourseInstructorList  $courseInstructors  The courses a person may schedule.
     * @param  CourseBook  $courses  Each course's name and length.
     * @param  AreaBook  $areas  The areas a class may be held in.
     * @param  EventDays  $days  The moment now.
     * @param  Dispatcher  $jobs  Pushes the notice to the events role.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventBook $events,
        private EventInstructors $instructors,
        private CourseInstructorList $courseInstructors,
        private CourseBook $courses,
        private AreaBook $areas,
        private EventDays $days,
        private Dispatcher $jobs,
    ) {}

    /**
     * The courses a person may schedule, by name; none for a person on no course's list.
     *
     * @param  Person  $person  The person.
     * @return list<CourseFacts>
     */
    public function coursesOf(Person $person): array
    {
        $keys = $this->courseInstructors->taughtBy($person->id);
        if ($keys === []) {
            return [];
        }
        $found = $this->courses->byKeys($keys);

        return array_values(array_filter(array_map(static fn (int $key): ?CourseFacts => $found[$key] ?? null, $keys)));
    }

    /**
     * The areas a class may be held in, by name; none for a person who may schedule no course, who is
     * offered nothing to hold one in.
     *
     * @param  list<CourseFacts>  $courses  The courses the person may schedule.
     * @return list<AreaSummary>
     */
    public function areasFor(array $courses): array
    {
        return $courses === [] ? [] : $this->areas->everyOffered();
    }

    /**
     * Schedule a class of a course, published at once, with the instructor as its one instructor.
     *
     * @param  Person  $instructor  Who schedules it, on the course's list of instructors.
     * @param  Course  $course  The course.
     * @param  string  $areaId  The public id of the area it is held in.
     * @param  list<MeetingInput>  $meetings  Its meetings, one at least, each with its end where the course states no length.
     * @param  bool  $allowDoubleBooking  Whether a meeting at a time the area is held is saved all the same.
     * @return Event|Refusal A refusal: `malformed` naming `meetings.N.startsAt` for a first meeting that
     *                       starts before now, or what {@see EventBook::create()} refuses of a class
     *                       (`unknownReference` naming `courseId` for a retired course, or `areaId` for
     *                       an area not on record or retired; `malformed` for a meeting with no end and
     *                       no length to take it from, or meetings that overlap; `areaClash`);
     *                       `eventIncomplete` where the course lacks what publishing needs; or
     *                       `notCourseInstructor` for a caller taken off the list meanwhile.
     */
    public function schedule(Person $instructor, Course $course, string $areaId, array $meetings, bool $allowDoubleBooking): Event|Refusal
    {
        $early = self::startsInThePast($meetings, $this->days->now());
        if ($early !== null) {
            return $early;
        }
        try {
            return $this->database->transaction(function () use ($instructor, $course, $areaId, $meetings, $allowDoubleBooking): Event|Refusal {
                $event = $this->events->create(new EventInput(['courseId'], courseId: $course->public_id), null, new EventPlaceInput(EventPlaceType::Area, areaId: $areaId), $meetings, $allowDoubleBooking);
                if ($event instanceof Refusal) {
                    return self::asSent($event);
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

                return $published;
            });
        } catch (ClassSchedulingRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * The refusal of a first meeting that starts before now, naming it; null where none does.
     *
     * @param  list<MeetingInput>  $meetings  The meetings, in the order sent.
     * @param  \DateTimeInterface  $now  The moment now.
     */
    private static function startsInThePast(array $meetings, \DateTimeInterface $now): ?Refusal
    {
        $first = null;
        foreach ($meetings as $index => $meeting) {
            if ($first === null || $meeting->startsAt < $meetings[$first]->startsAt) {
                $first = $index;
            }
        }
        if ($first === null || $meetings[$first]->startsAt > $now) {
            return null;
        }

        return StandardRefusals::malformed(["meetings.{$first}.startsAt" => 'A class is scheduled to start later than now.'], 'The first meeting starts before now.');
    }

    /**
     * A refusal of the making of the class, with the field of the place named as this call names it.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private static function asSent(Refusal $refusal): Refusal
    {
        if (! array_key_exists('place.areaId', $refusal->fields)) {
            return $refusal;
        }
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields[$field === 'place.areaId' ? 'areaId' : $field] = $words;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, $fields, $refusal->permission, $refusal->audience, $refusal->certifications, $refusal->checkIn);
    }
}
