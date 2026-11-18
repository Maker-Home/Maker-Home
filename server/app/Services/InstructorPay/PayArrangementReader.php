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
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Support\InstructorPay\PayTerms;

/**
 * How the instructors of courses and classes are paid, worked out when asked and never stored
 * (docs/design.md INS-3, P6). The arrangement in force for a class is its own, or else its course's; with
 * neither it is none set. The shares in force are those stored while they name exactly the people who
 * teach the class now, and otherwise equal parts. A class whose attendance was submitted answers what it
 * kept at that moment ({@see PayAtSubmission}), whatever its course or its instructors say since: kept
 * with none set, it answers none set, with its shares worked out now, until its one set. One submitted
 * before anything was kept answers as any other. A page of courses is read in one statement, and
 * a page of classes in a fixed number, however many it holds. While the migration that adds the tables is
 * pending, nothing is set and every share is equal; while the one that adds what is kept is pending,
 * nothing is kept.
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
        $answers = [];
        foreach ($this->inForceOfEvents($events) as $key => [$terms, $fromCourse, $shares, $equal]) {
            $answers[$key] = new EventPayArrangement(
                $terms?->type,
                $terms?->amount === null ? null : Money::of($terms->amount),
                $terms?->per,
                $terms?->hours,
                $terms?->percent,
                $terms?->materialsFeeCounts,
                $fromCourse,
                array_map(static fn (array $share): PayShare => new PayShare($share[0]->publicId(), $share[0]->name, $share[1]), $shares),
                $equal,
            );
        }

        return $answers;
    }

    /**
     * The terms, whether they are the course's, the shares and whether they are equal parts, in force for
     * each of some events: what a class kept when its attendance was submitted, and otherwise as worked
     * out now.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, array{0: ?PayTerms, 1: bool, 2: list<array{0: Person, 1: int}>, 3: bool}> By the events' row keys: the terms, null for none set; whether they are its course's; each instructor with their percent, in the class's order; whether those are equal parts.
     */
    public function inForceOfEvents(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $kept = $this->keptOf($events);
        $withTerms = array_filter($kept, static fn (SubmittedPayArrangement $row): bool => $row->keptTerms() !== null);
        $inForce = $this->termsOfEvents($events, $kept);
        // A class kept with none set has no shares kept: its shares are worked out now, as any class's.
        $shared = array_values(array_filter($events, static fn (Event $event): bool => ! isset($withTerms[$event->id])));
        $stored = $this->storedShares(array_map(static fn (Event $event): int => $event->id, $shared));
        $teaching = $this->instructors->of($shared);
        $keptShares = $this->keptShares($withTerms);
        $answers = [];
        foreach ($events as $event) {
            $row = $withTerms[$event->id] ?? null;
            if ($row instanceof SubmittedPayArrangement) {
                $answers[$event->id] = [$row->keptTerms(), $row->from_course, $keptShares[$event->id] ?? [], $row->shares_equal];

                continue;
            }
            [$terms, $fromCourse] = $inForce[$event->id];
            [$shares, $equal] = self::sharesInForce($teaching[$event->id] ?? [], $stored[$event->id] ?? []);
            $answers[$event->id] = [$terms, $fromCourse, $shares, $equal];
        }

        return $answers;
    }

    /**
     * What each of some classes kept when its attendance was submitted, in one statement; nothing for a
     * class not submitted, or submitted before anything was kept.
     *
     * @param  list<Event>  $events  The classes.
     * @return array<int, SubmittedPayArrangement> By the classes' row keys, for those that kept it.
     */
    public function keptOf(array $events): array
    {
        $keys = array_values(array_map(static fn (Event $event): int => $event->id, array_filter($events, static fn (Event $event): bool => $event->attendance_submitted_at !== null)));
        if ($keys === [] || ! $this->tables->keptAreThere()) {
            return [];
        }
        $kept = [];
        foreach (SubmittedPayArrangement::query()->whereIn('event_id', $keys)->get()->all() as $row) {
            $kept[$row->event_id] = $row;
        }

        return $kept;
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
     * The terms in force for each of some classes, in a fixed number of statements: what it kept when its
     * attendance was submitted, none set where it kept none set, or else its own, or else its course's, and
     * whether they are its course's.
     *
     * @param  list<Event>  $events  The classes.
     * @param  ?array<int, SubmittedPayArrangement>  $kept  What they kept, where it is read already; null to read it.
     * @return array<int, array{0: ?PayTerms, 1: bool}> By the classes' row keys: the terms, null for none set, and whether they are its course's.
     */
    public function termsOfEvents(array $events, ?array $kept = null): array
    {
        $kept ??= $this->keptOf($events);
        $terms = $this->liveTermsOf(array_values(array_filter($events, static fn (Event $event): bool => ! isset($kept[$event->id]))));
        foreach ($kept as $key => $row) {
            $terms[$key] = [$row->keptTerms(), $row->from_course];
        }

        return $terms;
    }

    /**
     * The terms in force now for each of some classes, in two statements: each one's own, or else its
     * course's, and whether they are its course's.
     *
     * @param  list<Event>  $events  The classes.
     * @return array<int, array{0: ?PayTerms, 1: bool}> By the classes' row keys: the terms, null for none set, and whether they are its course's.
     */
    private function liveTermsOf(array $events): array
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
     * divided among them in whole percents, the points left over going one each to the people of the lowest
     * row keys, so that a change of a name, which moves the class's order, moves no point.
     *
     * @param  list<Person>  $teaching  Who teaches the class, in its order.
     * @param  array<int, int>  $stored  The percents stored, by the people's row keys.
     * @return array{0: list<array{0: Person, 1: int}>, 1: bool} Each instructor with their percent in the class's order, and whether they are equal parts.
     */
    public static function sharesInForce(array $teaching, array $stored): array
    {
        $keys = array_map(static fn (Person $person): int => $person->id, $teaching);
        $named = array_keys($stored);
        sort($keys);
        sort($named);
        $equal = $stored === [] || $keys !== $named;
        $count = count($teaching);
        $rank = array_flip($keys);
        $shares = [];
        foreach ($teaching as $person) {
            $percent = $equal ? intdiv(100, $count) + ($rank[$person->id] < 100 % $count ? 1 : 0) : $stored[$person->id];
            $shares[] = [$person, $percent];
        }

        return [$shares, $equal];
    }

    /**
     * The shares some classes kept when their attendance was submitted, each person once in the order kept,
     * the shares of two people merged into one added together: two statements, and none where nothing is kept.
     *
     * @param  array<int, SubmittedPayArrangement>  $kept  What the classes kept, by their row keys.
     * @return array<int, list<array{0: Person, 1: int}>> For each class, each instructor with their percent.
     */
    private function keptShares(array $kept): array
    {
        if ($kept === []) {
            return [];
        }
        $rows = SubmittedPayShare::query()->whereIn('event_id', array_keys($kept))->orderBy('id')->get()->all();
        if ($rows === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (SubmittedPayShare $row): int => $row->person_id, $rows))))->get()->keyBy('id');
        $percents = [];
        foreach ($rows as $row) {
            $percents[$row->event_id][$row->person_id] = ($percents[$row->event_id][$row->person_id] ?? 0) + $row->percent;
        }
        $shares = [];
        foreach ($percents as $eventKey => $byPerson) {
            foreach ($byPerson as $personKey => $percent) {
                $person = $people->get($personKey);
                if ($person instanceof Person) {
                    $shares[$eventKey][] = [$person, $percent];
                }
            }
        }

        return $shares;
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
        if ($keys === [] || ! $this->tables->areThere()) {
            return [];
        }
        $shares = [];
        foreach (EventPayShare::query()->whereIn('event_id', $keys)->get()->all() as $row) {
            $shares[$row->event_id][$row->person_id] = $row->percent;
        }

        return $shares;
    }
}
