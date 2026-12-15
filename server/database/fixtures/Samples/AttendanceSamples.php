<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\RegistrationState;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Services\SessionReviews\SessionReviews;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\SessionReviews\SessionReviewAnswer;
use App\Support\Sessions\CalendarFilter;
use App\Support\Sessions\ProgramDetails;

/**
 * A past sample class with its attendance taken (docs/design.md EVT-9, EVT-10, CERT-3), through the
 * registrations part as an instructor takes it, at the real now: of the classes that ended in the past
 * weeks, the latest before the last with two people confirmed or more, taught by the first sample
 * member who signs in, put on its program's list of instructors first, has each person
 * confirmed checked in, the first of them late, but the last, who is marked a
 * no-show; each person checked in is given what they lack of the joined lists of what the program grants
 * ({@see SampleRequirements}; CERT-15) and marked completed, but the second of three or more, whom the
 * teacher marks Did not complete with a note (EVT-10); and its attendance is submitted by the sample
 * admin, which grants what its program grants. Its program asks for reviews from then, and each person checked in
 * is asked for one, the first answering theirs (EVT-47). The last session that ended is left with nothing taken, as
 * the instructors chapter leaves it. Only the set's own classes are taken, and one that names nobody
 * yet but the set's class instructor is passed over where its program is retired, since a retired program takes no new instructor. Once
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
     * @param  SessionLists  $lists  The calendar, for the classes.
     * @param  SessionRepository  $repository  Whether each session is over.
     * @param  SessionInstructors  $instructors  Who teaches it.
     * @param  Programs  $programs  The class's program.
     * @param  ProgramInstructors  $programInstructors  Its program's list of instructors, which the teacher is put on first.
     * @param  CheckIns  $checkIns  Checks each person in, or marks them a no-show.
     * @param  Completions  $completions  Marks each completed.
     * @param  AttendanceSubmissions  $submissions  Submits its attendance.
     * @param  SampleRequirements  $sampleRequirements  Gives a person what the program's certifications ask before a mark.
     * @param  SessionReviews  $reviews  Asks for the session's reviews and answers the first (EVT-47).
     */
    public function __construct(
        private SessionLists $lists,
        private SessionRepository $repository,
        private SessionInstructors $instructors,
        private Programs $programs,
        private ProgramInstructors $programInstructors,
        private CheckIns $checkIns,
        private Completions $completions,
        private AttendanceSubmissions $submissions,
        private SampleRequirements $sampleRequirements,
        private SessionReviews $reviews,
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
     * Take the attendance of a past session, where none of those weeks has its attendance submitted.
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
        [$session, $confirmed] = $chosen;
        if ($this->namesNobodyYet($context, $session)) {
            $details = $this->classProgramOf($session);
            $program = $details === null ? null : $this->programs->record($details->id);
            $listed = $program === null ? true : $this->programInstructors->add(null, $program, $teacher);
            $named = $listed instanceof Refusal ? $listed : $this->instructors->set($session, [$teacher]);
            if ($named instanceof Refusal) {
                throw new \LogicException('A sample class refused its instructor: '.$named->devMessage);
            }
        }
        $made = 0;
        $granted = $this->classProgramOf($session) === null ? [] : array_values((new Certification)->newQuery()->where('program_id', $session->program_id)->whereNull('retired_at')->get()->all());
        foreach ($confirmed as $place => $registration) {
            $last = $place === count($confirmed) - 1 && $place > 0;
            $done = $last
                ? $this->checkIns->markNoShow($registration, true)
                : $this->checkIns->checkIn($session, $registration, $place === 0, true, ActedBy::person($teacher));
            if ($done instanceof Refusal) {
                throw new \LogicException('A sample check-in was refused: '.$done->devMessage);
            }
            $made++;
            if ($done instanceof CheckIn && $done->checked_in_at !== null) {
                $made += $this->sampleRequirements->before((new Person)->newQuery()->whereKey($registration->person_id)->firstOrFail(), $granted, $context->admin()) ?? 0;
            }
            if (! $done instanceof CheckIn || $done->checked_in_at === null) {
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
        $program = $this->classProgramOf($session) === null ? null : (new Program)->newQuery()->whereKey($session->program_id)->first();
        if ($program !== null && $program->reviews_asked === false && $program->retired_at === null) {
            $asks = $this->programs->change($program, new ProgramChange(null, null, null, false, null, false, null, null, reviewsAsked: true, reviewsAskedSent: true));
            if ($asks instanceof Refusal) {
                throw new \LogicException('A sample program refused to ask for reviews: '.$asks->devMessage);
            }
        }
        $submitted = $this->submissions->submit($session, ActedBy::person($context->admin()));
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
     * @param  Session  $session  The class, its attendance submitted.
     * @return int How many reviews were made and answered.
     */
    private function reviewed(Session $session): int
    {
        $made = $this->reviews->askFor($session);
        $first = $this->reviews->ofClass($session)[0] ?? null;
        if ($first === null) {
            return $made;
        }
        $answered = $this->reviews->submit($first, [new SessionReviewAnswer('overall', rating: 5), new SessionReviewAnswer('recommend', yes: true), new SessionReviewAnswer('instructor', rating: 4), new SessionReviewAnswer('comments', words: self::REVIEW)], true);

        return $answered instanceof Refusal ? $made : $made + 1;
    }

    /**
     * Whether a class names no instructor but the set's class instructor, who teaches each class as it is
     * published ({@see SessionSamples}), so the teacher is named on it in their place.
     *
     * @param  SampleContext  $context  The load.
     * @param  Session  $session  The class.
     */
    private function namesNobodyYet(SampleContext $context, Session $session): bool
    {
        $sessionInstructor = $context->people[SessionSamples::CLASS_INSTRUCTOR] ?? null;

        return array_filter($this->instructors->of([$session])[$session->id] ?? [], static fn (Person $person): bool => $person->id !== $sessionInstructor?->id) === [];
    }

    /**
     * Whether a class names no instructor yet and its program is retired: a retired program takes no new
     * instructor, so the teacher cannot be put on it, and the class is passed over for an earlier one.
     *
     * @param  SampleContext  $context  The load.
     * @param  Session  $session  The class.
     */
    private function takesNoTeacher(SampleContext $context, Session $session): bool
    {
        if ($this->classProgramOf($session) === null || ! $this->namesNobodyYet($context, $session)) {
            return false;
        }

        return ($this->programs->getByKeys([$session->program_id])[$session->program_id] ?? null)?->retired === true;
    }

    /**
     * The class whose attendance this chapter takes, where it takes one now: of the set's own classes that
     * ended in the past weeks, the latest before the last with two people confirmed or more; null where a
     * class the teacher teaches has its attendance submitted already, or there is none. The pay
     * arrangements chapter asks it before this chapter takes it, so the class keeps the arrangement of its
     * program as its attendance is submitted ({@see PayArrangementSamples}).
     *
     * @param  SampleContext  $context  The load.
     */
    public function classToTake(SampleContext $context): ?Session
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        $chosen = $teacher === null ? null : $this->chosen($context, $teacher);

        return $chosen === null ? null : $chosen[0];
    }

    /**
     * The class to take and its people confirmed; null where none is taken now.
     *
     * @param  SampleContext  $context  The load.
     * @param  Person  $teacher  The sample member who teaches it.
     * @return ?array{0: Session, 1: list<Registration>}
     */
    private function chosen(SampleContext $context, Person $teacher): ?array
    {
        $from = $context->dayOf($context->now->modify('-'.self::DAYS_BACK.' days'));
        $until = $context->dayOf($context->now->modify('+1 day'));
        $found = AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar(new CalendarFilter($from, $until, type: ProgramType::ClassProgram), true, $page));
        // Only the set's own classes are taken, and only one the teacher teaches counts as taken already:
        // another class on record, of a test or of an admin, is left as it is and stops nothing.
        $titles = array_column(SampleSetWords::SESSIONS, 'title');
        $ended = array_values(array_filter($found, fn (Session $session): bool => $session->canceled_at === null
            && in_array($this->repository->rulesOf($session)->title, $titles, true)
            && $this->repository->isOver($session)));
        $teaches = (new SessionInstructor)->newQuery()->where('person_id', $teacher->id)->select('session_id');
        if ((new Session)->newQuery()->whereNotNull('attendance_submitted_at')->whereIn('id', $teaches)->exists()) {
            return null;
        }
        $class = null;
        $confirmed = [];
        foreach (array_reverse(array_slice($ended, 0, -1)) as $candidate) {
            if ($this->takesNoTeacher($context, $candidate)) {
                continue;
            }
            $confirmed = array_values(array_filter(
                (new Registration)->newQuery()->where('session_id', $candidate->id)->orderBy('id')->get()->all(),
                static fn (Registration $registration): bool => $registration->state() === RegistrationState::Confirmed,
            ));
            if (count($confirmed) >= self::FEWEST) {
                $class = $candidate;
                break;
            }
        }
        if ($class === null) {
            return null;
        }

        return [$class, $confirmed];
    }

    /**
     * A session's program where it is a class; null for a session of an event.
     *
     * @param  Session  $session  The session.
     */
    private function classProgramOf(Session $session): ?ProgramDetails
    {
        $details = $this->programs->getByKeys([$session->program_id])[$session->program_id] ?? null;

        return $details?->isClass() === true ? $details : null;
    }
}
