<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Events\EventType;
use App\Enums\Events\RegistrationState;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\ClassReviews\ClassReviews;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventLists;
use App\Services\Events\EventRepository;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\ClassReviews\ClassReviewAnswer;
use App\Support\Courses\CourseChange;
use App\Support\Events\CalendarFilter;
use App\Support\Refusal;

/**
 * A past sample class with its attendance taken (docs/design.md EVT-9, EVT-10, CERT-3), through the
 * registrations part as an instructor takes it, at the real now: of the classes that ended in the past
 * weeks, the latest before the last with two people confirmed or more, taught by the first sample
 * member who signs in, put on its course's list of instructors first, has each person
 * confirmed checked in at its first meeting, the first of them late, but the last, who is marked a
 * no-show; each person checked in is given what they lack of the joined lists of what the course grants
 * ({@see SampleRequirements}; CERT-15) and marked completed, but the second of three or more, whom the
 * teacher marks Did not complete with a note (EVT-10); and its attendance is submitted by the sample
 * admin, which grants what its course grants. Its course asks for reviews from then, and each person checked in
 * is asked for one, the first answering theirs (EVT-47). The last class that ended is left with nothing taken, as
 * the instructors chapter leaves it. Only the set's own classes are taken, and one that names nobody
 * yet but the set's class instructor is passed over where its course is retired, since a retired course takes no new instructor. Once
 * a class the teacher teaches has its attendance submitted nothing more is taken, so a second load, or a load weeks on, adds
 * nothing; a class of anyone else's with its attendance submitted stops nothing.
 */
final readonly class AttendanceSamples implements SampleChapter
{
    /** The roster number of the sample member who teaches it. */
    private const int TEACHER = 0;

    /** The teacher's note on the person who came and did not finish. */
    private const string NOTE = 'Left before the hands-on part. Needs to do the practice cuts again before the next class.';

    /** What the first person checked in writes in their review. */
    private const string REVIEW = 'Clear and patient. I would take the next one.';

    /** The fewest people confirmed for the class, so one comes late and one is a no-show. */
    private const int FEWEST = 2;

    /** How many days back the classes that ended are looked for. */
    private const int DAYS_BACK = 28;

    /**
     * @param  EventLists  $lists  The calendar, for the classes.
     * @param  EventRepository  $repository  Each class's meetings.
     * @param  EventInstructors  $instructors  Who teaches it.
     * @param  Courses  $courses  The class's course.
     * @param  CourseInstructors  $courseInstructors  Its course's list of instructors, which the teacher is put on first.
     * @param  CheckIns  $checkIns  Checks each person in, or marks them a no-show.
     * @param  Completions  $completions  Marks each completed.
     * @param  AttendanceSubmissions  $submissions  Submits its attendance.
     * @param  SampleRequirements  $sampleRequirements  Gives a person what the course's certifications ask before a mark.
     * @param  ClassReviews  $reviews  Asks for the class's reviews and answers the first (EVT-47).
     */
    public function __construct(
        private EventLists $lists,
        private EventRepository $repository,
        private EventInstructors $instructors,
        private Courses $courses,
        private CourseInstructors $courseInstructors,
        private CheckIns $checkIns,
        private Completions $completions,
        private AttendanceSubmissions $submissions,
        private SampleRequirements $sampleRequirements,
        private ClassReviews $reviews,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'attendance';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'attendance taken at a past class';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * No act through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Take the attendance of a past class, where none of those weeks has its attendance submitted.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return 0;
        }
        $chosen = $this->chosen($context, $teacher);
        if ($chosen === null) {
            return 0;
        }
        [$class, $confirmed, $meeting] = $chosen;
        if ($this->namesNobodyYet($context, $class)) {
            $details = $class->course_id === null ? null : ($this->courses->getByKeys([$class->course_id])[$class->course_id] ?? null);
            $course = $details === null ? null : $this->courses->record($details->id);
            $listed = $course === null ? true : $this->courseInstructors->add(null, $course, $teacher);
            $named = $listed instanceof Refusal ? $listed : $this->instructors->set($class, [$teacher]);
            if ($named instanceof Refusal) {
                throw new \LogicException('A sample class refused its instructor: '.$named->devMessage);
            }
        }
        $made = 0;
        $granted = $class->course_id === null ? [] : array_values((new Certification)->newQuery()->where('course_id', $class->course_id)->whereNull('retired_at')->get()->all());
        foreach ($confirmed as $place => $registration) {
            $last = $place === count($confirmed) - 1 && $place > 0;
            $done = $last
                ? $this->checkIns->markNoShow($registration, $meeting, true)
                : $this->checkIns->checkIn($class, $registration, $meeting, $place === 0, true, ActedBy::person($teacher));
            if ($done instanceof Refusal) {
                throw new \LogicException('A sample check-in was refused: '.$done->devMessage);
            }
            $made++;
            if ($done instanceof EventCheckIn && $done->checked_in_at !== null) {
                $made += $this->sampleRequirements->before((new Person)->newQuery()->whereKey($registration->person_id)->firstOrFail(), $granted, $context->admin()) ?? 0;
            }
            if (! $done instanceof EventCheckIn || $done->checked_in_at === null) {
                continue;
            }
            // The second of three or more came and did not finish, with the teacher's note (EVT-10).
            $marked = $place === 1 && count($confirmed) > 2
                ? $this->completions->setIncomplete($registration, self::NOTE, ActedBy::person($teacher), false)
                : $this->completions->set($registration, null, ActedBy::person($context->admin()), true);
            if (! $marked instanceof Refusal) {
                $made++;
            }
        }
        $course = $class->course_id === null ? null : (new Course)->newQuery()->whereKey($class->course_id)->first();
        if ($course !== null && $course->class_reviews_asked === false && $course->retired_at === null) {
            $asks = $this->courses->change($course, new CourseChange(null, null, null, false, null, false, null, null, classReviewsAsked: true, classReviewsAskedSent: true));
            if ($asks instanceof Refusal) {
                throw new \LogicException('A sample course refused to ask for reviews: '.$asks->devMessage);
            }
        }
        $submitted = $this->submissions->submit($class, ActedBy::person($context->admin()));
        if ($submitted instanceof Refusal) {
            throw new \LogicException('A sample class refused its attendance: '.$submitted->devMessage);
        }
        $made += $this->reviewed($submitted);

        return $made + 1;
    }

    /**
     * Ask the people checked in at the class for a review, as the hook's listener does (EVT-47), and answer the
     * first one, permission to quote given, so the reports and the summary have one to read.
     *
     * @param  Event  $class  The class, its attendance submitted.
     * @return int How many reviews were made and answered.
     */
    private function reviewed(Event $class): int
    {
        $made = $this->reviews->askFor($class);
        $first = $this->reviews->ofClass($class)[0] ?? null;
        if ($first === null) {
            return $made;
        }
        $answered = $this->reviews->submit($first, [new ClassReviewAnswer('overall', rating: 5), new ClassReviewAnswer('recommend', yes: true), new ClassReviewAnswer('instructor', rating: 4), new ClassReviewAnswer('comments', words: self::REVIEW)], true);

        return $answered instanceof Refusal ? $made : $made + 1;
    }

    /**
     * Whether a class names no instructor but the set's class instructor, who teaches each class as it is
     * published ({@see EventSamples}), so the teacher is named on it in their place.
     *
     * @param  SampleContext  $context  The load.
     * @param  Event  $class  The class.
     */
    private function namesNobodyYet(SampleContext $context, Event $class): bool
    {
        $classInstructor = $context->people[EventSamples::CLASS_INSTRUCTOR] ?? null;

        return array_filter($this->instructors->of([$class])[$class->id] ?? [], static fn (Person $person): bool => $person->id !== $classInstructor?->id) === [];
    }

    /**
     * Whether a class names no instructor yet and its course is retired: a retired course takes no new
     * instructor, so the teacher cannot be put on it, and the class is passed over for an earlier one.
     *
     * @param  SampleContext  $context  The load.
     * @param  Event  $class  The class.
     */
    private function takesNoTeacher(SampleContext $context, Event $class): bool
    {
        if ($class->course_id === null || ! $this->namesNobodyYet($context, $class)) {
            return false;
        }

        return ($this->courses->getByKeys([$class->course_id])[$class->course_id] ?? null)?->retired === true;
    }

    /**
     * The class whose attendance this chapter takes, where it takes one now: of the set's own classes that
     * ended in the past weeks, the latest before the last with two people confirmed or more; null where a
     * class the teacher teaches has its attendance submitted already, or there is none. The pay
     * arrangements chapter asks it before this chapter takes it, so the class keeps the arrangement of its
     * course as its attendance is submitted ({@see PayArrangementSamples}).
     *
     * @param  SampleContext  $context  The load.
     */
    public function classToTake(SampleContext $context): ?Event
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        $chosen = $teacher === null ? null : $this->chosen($context, $teacher);

        return $chosen === null ? null : $chosen[0];
    }

    /**
     * The class to take, its people confirmed and its first meeting; null where none is taken now.
     *
     * @param  SampleContext  $context  The load.
     * @param  Person  $teacher  The sample member who teaches it.
     * @return ?array{0: Event, 1: list<Registration>, 2: EventMeeting}
     */
    private function chosen(SampleContext $context, Person $teacher): ?array
    {
        $from = $context->dayOf($context->now->modify('-'.self::DAYS_BACK.' days'));
        $until = $context->dayOf($context->now->modify('+1 day'));
        $found = AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar(new CalendarFilter($from, $until, type: EventType::ClassOfCourse), true, $page));
        // Only the set's own classes are taken, and only one the teacher teaches counts as taken already:
        // another class on record, of a test or of an admin, is left as it is and stops nothing.
        $titles = array_column(SampleSetWords::EVENTS, 'title');
        $ended = array_values(array_filter($found, fn (Event $event): bool => $event->canceled_at === null
            && in_array($this->repository->rulesOf($event)->title, $titles, true)
            && $this->repository->isOver($this->repository->meetingsOf([$event])[$event->id] ?? [])));
        $teaches = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        if ((new Event)->newQuery()->whereNotNull('attendance_submitted_at')->whereIn('id', $teaches)->exists()) {
            return null;
        }
        $class = null;
        $confirmed = [];
        foreach (array_reverse(array_slice($ended, 0, -1)) as $candidate) {
            if ($this->takesNoTeacher($context, $candidate)) {
                continue;
            }
            $confirmed = array_values(array_filter(
                (new Registration)->newQuery()->where('event_id', $candidate->id)->orderBy('id')->get()->all(),
                static fn (Registration $registration): bool => $registration->state() === RegistrationState::Confirmed,
            ));
            if (count($confirmed) >= self::FEWEST) {
                $class = $candidate;
                break;
            }
        }
        $meeting = $class === null ? null : (($this->repository->meetingsOf([$class])[$class->id] ?? [])[0] ?? null);
        if ($class === null || $meeting === null) {
            return null;
        }

        return [$class, $confirmed, $meeting];
    }
}
