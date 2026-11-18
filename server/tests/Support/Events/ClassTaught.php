<?php

declare(strict_types=1);

namespace Tests\Support\Events;

use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Support\Events\EventPlaceInput;
use Database\Fixtures\EventFixture;
use Psr\Clock\ClockInterface;

/**
 * A published class coming up, taught by one person, made through the events part: for a test outside
 * the events part that needs a person who teaches (docs/design.md EVT-11, SEC-2).
 */
final readonly class ClassTaught
{
    /**
     * @param  SetUpForEvents  $ground  The category and the course.
     * @param  EventFixture  $events  Makes the class.
     * @param  EventInstructors  $instructors  Names who teaches it.
     * @param  CourseInstructors  $courseInstructors  Puts them on its course's list of instructors first.
     * @param  ClockInterface  $clock  The time now, for its start.
     * @param  EventBook  $book  Cancels a class.
     */
    public function __construct(
        private SetUpForEvents $ground,
        private EventFixture $events,
        private EventInstructors $instructors,
        private CourseInstructors $courseInstructors,
        private ClockInterface $clock,
        private EventBook $book,
    ) {}

    /**
     * A class three days from now that the person teaches.
     *
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the courses part refuses to list them or the events part to name them.
     */
    public function by(Person $person): Event
    {
        $course = $this->ground->twoPriceCourse($this->events->money(1000), $this->events->money(2000), $this->events->money(0));
        $event = $this->events->event('A class', [$this->ground->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The parking lot'), $this->clock->now()->modify('+3 days'), ['courseId' => $course->id]);
        if ($this->courseInstructors->add(null, (new Course)->newQuery()->whereKey($event->course_id)->firstOrFail(), $person) !== true || $this->instructors->set($event, [$person]) !== true) {
            throw new \LogicException('The course\'s list or the events part refused who teaches the class.');
        }

        return $event;
    }

    /**
     * A class three days from now that the person teaches, canceled since.
     *
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the events part refuses to cancel it.
     */
    public function canceledBy(Person $person): Event
    {
        $canceled = $this->book->cancel($this->by($person), 'The room flooded.');
        if (! $canceled instanceof Event) {
            throw new \LogicException('The events part refused to cancel the class.');
        }

        return $canceled;
    }

    /**
     * A private class three days from now that the person teaches: never published, and counted as any
     * other class is.
     *
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the courses part refuses to list them or the events part to name them.
     */
    public function privateBy(Person $person): Event
    {
        $course = $this->ground->twoPriceCourse($this->events->money(1000), $this->events->money(2000), $this->events->money(0));
        $event = $this->events->event('A private class', [$this->ground->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The parking lot'), $this->clock->now()->modify('+3 days'), ['courseId' => $course->id, 'private' => true], publish: false);

        return $this->named($event, $person);
    }

    /**
     * A published event three days from now with no course and nobody registering for it, which the person
     * hosts: it has no roster to take.
     *
     * @param  Person  $person  Who hosts it.
     *
     * @throws \LogicException When the events part refuses to name them.
     */
    public function hostedWithoutRegistration(Person $person): Event
    {
        $event = $this->events->event('A meetup', [$this->ground->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The parking lot'), $this->clock->now()->modify('+3 days'), ['registration' => EventRegistration::None]);

        return $this->named($event, $person);
    }

    /**
     * Name a person on an event, put on its course's list first where it has a course.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who teaches it.
     *
     * @throws \LogicException When the courses part refuses to list them or the events part to name them.
     */
    private function named(Event $event, Person $person): Event
    {
        $course = $event->course_id === null ? null : (new Course)->newQuery()->whereKey($event->course_id)->firstOrFail();
        if (($course !== null && $this->courseInstructors->add(null, $course, $person) !== true) || $this->instructors->set($event, [$person]) !== true) {
            throw new \LogicException('The course\'s list or the events part refused who teaches the event.');
        }

        return $event;
    }
}
