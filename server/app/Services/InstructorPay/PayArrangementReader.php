<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Http\Resources\InstructorPay\EventPayArrangement;
use App\Http\Resources\InstructorPay\PayArrangement;
use App\Http\Resources\InstructorPay\PayShare;
use App\Http\Resources\Memberships\Money;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\InstructorPay\CoursePayArrangement;
use App\Models\InstructorPay\EventPayArrangement as EventPayArrangementRecord;
use App\Models\InstructorPay\EventPayShare;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Support\InstructorPay\PayTerms;

/**
 * How the instructors of courses and classes are paid, worked out when asked and never stored
 * (docs/design.md INS-3, P6). The arrangement in force for a class is its own, or else its course's; with
 * neither it is none set. The shares in force are those stored while they name exactly the people who
 * teach the class now, and otherwise equal parts. A page of courses is read in one statement, and a page
 * of classes in five, however many it holds. While the migration that adds the tables is pending, nothing
 * is set and every share is equal.
 */
final readonly class PayArrangementReader
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  EventInstructors  $instructors  Who teaches each class.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private EventInstructors $instructors,
    ) {}

    /**
     * The arrangement of each of some courses.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, PayArrangement> By the courses' row keys.
     */
    public function ofCourses(array $courses): array
    {
        $stored = $this->courseTerms(array_map(static fn (Course $course): int => $course->id, $courses));
        $answers = [];
        foreach ($courses as $course) {
            $answers[$course->id] = PayArrangement::of($stored[$course->id] ?? null);
        }

        return $answers;
    }

    /**
     * The arrangement and the shares in force of each of some events.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, EventPayArrangement> By the events' row keys.
     */
    public function ofEvents(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $keys = array_map(static fn (Event $event): int => $event->id, $events);
        $inForce = $this->termsOfEvents($events);
        $stored = $this->storedShares($keys);
        $teaching = $this->instructors->of($events);
        $answers = [];
        foreach ($events as $event) {
            [$terms, $fromCourse] = $inForce[$event->id];
            [$shares, $equal] = self::sharesInForce($teaching[$event->id] ?? [], $stored[$event->id] ?? []);
            $answers[$event->id] = new EventPayArrangement(
                $terms?->type,
                $terms?->amount === null ? null : Money::of($terms->amount),
                $terms?->per,
                $terms?->hours,
                $terms?->percent,
                $terms?->materialsFeeCounts,
                $fromCourse,
                $shares,
                $equal,
            );
        }

        return $answers;
    }

    /**
     * The terms in force for one class, its own or else its course's; null for none set.
     *
     * @param  Event  $event  The class.
     */
    public function termsInForce(Event $event): ?PayTerms
    {
        return $this->termsOfEvents([$event])[$event->id][0];
    }

    /**
     * The terms in force for each of some classes, in two statements: each one's own, or else its
     * course's, and whether they are its course's.
     *
     * @param  list<Event>  $events  The classes.
     * @return array<int, array{0: ?PayTerms, 1: bool}> By the classes' row keys: the terms, null for none set, and whether they are its course's.
     */
    public function termsOfEvents(array $events): array
    {
        $own = $this->eventTerms(array_map(static fn (Event $event): int => $event->id, $events));
        $courseKeys = [];
        foreach ($events as $event) {
            if (! isset($own[$event->id]) && $event->course_id !== null) {
                $courseKeys[] = $event->course_id;
            }
        }
        $ofCourses = $this->courseTerms(array_values(array_unique($courseKeys)));
        $terms = [];
        foreach ($events as $event) {
            $courseTerms = isset($own[$event->id]) || $event->course_id === null ? null : $ofCourses[$event->course_id] ?? null;
            $terms[$event->id] = [$own[$event->id] ?? $courseTerms, $courseTerms !== null];
        }

        return $terms;
    }

    /**
     * The shares in force: those stored where they name exactly the people who teach, and otherwise 100
     * divided among them in whole percents, the points left over going one each to the first of them.
     *
     * @param  list<Person>  $teaching  Who teaches the class, in its order.
     * @param  array<int, int>  $stored  The percents stored, by the people's row keys.
     * @return array{0: list<PayShare>, 1: bool} The shares, and whether they are equal parts.
     */
    public static function sharesInForce(array $teaching, array $stored): array
    {
        $keys = array_map(static fn (Person $person): int => $person->id, $teaching);
        $named = array_keys($stored);
        sort($keys);
        sort($named);
        $equal = $stored === [] || $keys !== $named;
        $count = count($teaching);
        $shares = [];
        foreach ($teaching as $index => $person) {
            $percent = $equal ? intdiv(100, $count) + ($index < 100 % $count ? 1 : 0) : $stored[$person->id];
            $shares[] = new PayShare($person->publicId(), $person->name, $percent);
        }

        return [$shares, $equal];
    }

    /**
     * The terms stored on some courses, in one statement.
     *
     * @param  list<int>  $keys  The courses' row keys.
     * @return array<int, PayTerms> By the courses' row keys, for those that have one.
     */
    private function courseTerms(array $keys): array
    {
        if ($keys === [] || ! $this->tables->areThere()) {
            return [];
        }
        $terms = [];
        foreach (CoursePayArrangement::query()->whereIn('course_id', $keys)->get()->all() as $row) {
            $terms[$row->course_id] = $row->terms();
        }

        return $terms;
    }

    /**
     * The terms stored on some classes, in one statement.
     *
     * @param  list<int>  $keys  The classes' row keys.
     * @return array<int, PayTerms> By the classes' row keys, for those that have one.
     */
    private function eventTerms(array $keys): array
    {
        if ($keys === [] || ! $this->tables->areThere()) {
            return [];
        }
        $terms = [];
        foreach (EventPayArrangementRecord::query()->whereIn('event_id', $keys)->get()->all() as $row) {
            $terms[$row->event_id] = $row->terms();
        }

        return $terms;
    }

    /**
     * The shares stored of some classes, in one statement.
     *
     * @param  list<int>  $keys  The classes' row keys.
     * @return array<int, array<int, int>> For each class, each percent by the person's row key.
     */
    private function storedShares(array $keys): array
    {
        if (! $this->tables->areThere()) {
            return [];
        }
        $shares = [];
        foreach (EventPayShare::query()->whereIn('event_id', $keys)->get()->all() as $row) {
            $shares[$row->event_id][$row->person_id] = $row->percent;
        }

        return $shares;
    }
}
