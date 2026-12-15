<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Sessions\ProgramType;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\People\PersonPhotos;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\SessionChangeRequests\SessionSignUps;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionLinks;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Sessions\CalendarFilter;
use App\Support\Sessions\CategoryDetails;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionLinkInput;

/**
 * Who teaches some of the sample classes (docs/design.md EVT-11, POR-12), set through the events part as an
 * admin sets it, at the real now: the next session to come is taught by the first sample member who signs
 * in, with the second beside them; a later one by the third, the first of them that somebody is signed up
 * for and that has not started where one is, so a request of theirs to move it waits for an admin and has
 * a class to move ({@see SessionChangeRequestSamples}); and the last session that ended in the
 * past days by the first again, so their menu offers Teaching with a class coming and one whose attendance
 * is still to be submitted. A class that names an instructor already, besides the set's class instructor
 * who teaches each as it is published ({@see SessionSamples}), is left as it is, and a person who
 * teaches a class to come already is given none more, so a second load on the same day adds nothing. Each
 * person is first put on the list of instructors of the class's program, as a session's instructors come from
 * it (CERT-11). Each person named on a load who has not given a photo is given one where a
 * store of files is in use, so a session's page shows it beside their name. Only the set's own classes, those
 * that name one of its categories, are looked at, so a class something else made is left as it is. The
 * next class the first of them teaches lists three links of its own, their slides, a video and plans, where
 * it lists none yet (EVT-11).
 */
final readonly class InstructorSamples implements SampleChapter
{
    /** The roster numbers of the sample members who teach, each a member who signs in. */
    private const array TEACHERS = [0, 1, 2];

    /** The links the instructor of the next session sets for it: each title, description and web address. */
    private const array LINKS = [
        ['Slides for this class', 'The slides shown in class, to read again at home.', 'https://slides.example.com/class/intro-slides'],
        ['Technique video', 'A short video of the technique, step by step.', 'https://video.example.com/watch/class-technique'],
        ['Practice project plans', '', 'https://files.example.com/class/practice-project.pdf'],
    ];

    /** How many days back the last session that ended is looked for. */
    private const int DAYS_BACK = 10;

    /** How many days ahead the classes to come are looked for. */
    private const int DAYS_AHEAD = 60;

    /**
     * @param  SessionLists  $lists  The calendar, for the classes.
     * @param  SessionRepository  $repository  Whether each session is over.
     * @param  SessionInstructors  $instructors  Who teaches each.
     * @param  Programs  $programs  Each class's program.
     * @param  ProgramInstructors  $programInstructors  Each program's list of instructors.
     * @param  PersonPhotos  $photos  The photo each gives.
     * @param  SessionSignUps  $signUps  Which classes somebody is signed up for.
     * @param  SessionRules  $rules  The categories each class names.
     * @param  SessionLinks  $links  The links of the next session the first sample member teaches.
     */
    public function __construct(
        private SessionLists $lists,
        private SessionRepository $repository,
        private SessionInstructors $instructors,
        private Programs $programs,
        private ProgramInstructors $programInstructors,
        private PersonPhotos $photos,
        private SessionSignUps $signUps,
        private SessionRules $rules,
        private SessionLinks $links,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructors';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'instructors of classes';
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
     * Name the instructors of the next two classes to come and of the last one that ended, and give each
     * person named who has none a photo.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $teachers = [];
        foreach (self::TEACHERS as $number) {
            if (! isset($context->people[$number])) {
                return 0;
            }
            $teachers[] = $context->people[$number];
        }
        $today = $context->today();
        $coming = array_values(array_filter($this->classes($context, $today, self::DAYS_AHEAD, true), fn (Session $session): bool => ! $this->repository->isOver($session)));
        $ended = array_values(array_filter($this->classes($context, $context->dayOf($context->now->modify('-'.self::DAYS_BACK.' days')), self::DAYS_BACK, false), fn (Session $session): bool => $this->repository->isOver($session)));
        $made = 0;
        $named = [];
        // The later sessiones: those somebody is signed up for that have not started first, then the others
        // somebody is signed up for, then the rest, each group in the order it starts.
        $later = array_slice($coming, 1);
        $signedUp = $this->signUps->signedUpAt(array_map(static fn (Session $session): int => $session->id, $later));
        $rank = static fn (Session $session): int => ! in_array($session->id, $signedUp, true) ? 2 : ($session->starts_at->toDateTimeImmutable() > $context->now ? 0 : 1);
        $later = [...array_filter($later, static fn (Session $session): bool => $rank($session) === 0), ...array_filter($later, static fn (Session $session): bool => $rank($session) === 1), ...array_filter($later, static fn (Session $session): bool => $rank($session) === 2)];
        foreach ([[$coming, [$teachers[0], $teachers[1]], $teachers[0]], [$later, [$teachers[2]], $teachers[2]], [array_reverse($ended), [$teachers[0]], $teachers[0]]] as [$sessions, $people, $unlessTeaching]) {
            $rows = $this->name($sessions, $people, $unlessTeaching, $context->people[SessionSamples::CLASS_INSTRUCTOR] ?? null);
            $made += $rows;
            foreach ($rows > 0 ? $people : [] as $person) {
                $named[$person->id] = $person;
            }
        }
        $made += $this->linked($coming, $teachers[0]);
        // Each person named now who has not given a photo is given one, where a store of files is in use.
        foreach ($named as $teacher) {
            if ($this->photos->recordOf($teacher) !== null) {
                continue;
            }
            $picture = new \SplTempFileObject;
            $picture->fwrite((string) base64_decode(SampleSetWords::PHOTO_BASE64, true));
            $picture->rewind();
            $made += $this->photos->put($teacher, $picture) instanceof StoredFile ? 1 : 0;
        }

        return $made;
    }

    /**
     * Give the first of some classes that names a person to teach it the links an instructor sets for their
     * class, their slides and a video, where it lists none yet (EVT-11).
     *
     * @param  list<Session>  $sessions  The classes to come, the first first.
     * @param  Person  $teacher  The person whose class is given them.
     * @return int How many rows were made.
     */
    private function linked(array $sessions, Person $teacher): int
    {
        $taught = $this->instructors->of($sessions);
        foreach ($sessions as $session) {
            if (! in_array($teacher->id, array_map(static fn (Person $person): int => $person->id, $taught[$session->id] ?? []), true)) {
                continue;
            }
            if (($this->links->of([$session->id])[$session->id] ?? []) !== []) {
                return 0;
            }
            $links = array_map(static fn (array $link): SessionLinkInput => new SessionLinkInput(...$link), self::LINKS);
            $set = $this->links->set($session, $links);
            if ($set instanceof Refusal) {
                throw new \LogicException('A sample class refused its links: '.$set->devMessage);
            }

            return count($links);
        }

        return 0;
    }

    /**
     * Name some people in place of who teaches the first of some classes that names nobody yet but the
     * set's class instructor, unless a person given is named on one of them already.
     *
     * @param  list<Session>  $sessions  The classes, the one to name first.
     * @param  list<Person>  $people  Who teaches it.
     * @param  Person  $unlessTeaching  A person who, teaching one of the classes already, is given none more.
     * @param  ?Person  $sessionInstructor  The set's class instructor, who is taken off; null where the load has none.
     * @return int How many rows were made.
     */
    private function name(array $sessions, array $people, Person $unlessTeaching, ?Person $sessionInstructor): int
    {
        $taught = $this->instructors->of($sessions);
        // Named on one already, read from who is named and not from whether they reach it now: a class
        // ended some days ago and never submitted is closed to its instructors, and they are named on it all the same.
        foreach ($taught as $named) {
            if (in_array($unlessTeaching->id, array_map(static fn (Person $person): int => $person->id, $named), true)) {
                return 0;
            }
        }
        foreach ($sessions as $session) {
            if (array_filter($taught[$session->id] ?? [], static fn (Person $person): bool => $person->id !== $sessionInstructor?->id) !== []) {
                continue;
            }
            $this->onProgramList($session, $people);
            $set = $this->instructors->set($session, $people);
            if ($set instanceof Refusal) {
                throw new \LogicException('A sample class refused its instructors: '.$set->devMessage);
            }

            return count($people);
        }

        return 0;
    }

    /**
     * Put some people on the list of instructors of a class's program, as an admin adds them on the
     * program's page, so they may be named on the class (CERT-11). One on it already is left as they are.
     *
     * @param  Session  $session  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function onProgramList(Session $session, array $people): void
    {
        $details = $this->classProgramOf($session);
        $program = $details === null ? null : $this->programs->record($details->id);
        if ($program === null) {
            return;
        }
        foreach ($people as $person) {
            $added = $this->programInstructors->add(null, $program, $person);
            if ($added instanceof Refusal) {
                throw new \LogicException('A sample program refused an instructor: '.$added->devMessage);
            }
        }
    }

    /**
     * The published sessiones not canceled that start on some days, in the order they start.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  int  $days  How many days after it the last is.
     * @param  bool  $comingOnly  Whether only classes still to end are kept.
     * @return list<Session>
     */
    private function classes(SampleContext $context, string $from, int $days, bool $comingOnly): array
    {
        $until = $context->dayOf($context->morningOf($from)->modify('+'.$days.' days'));
        $filter = new CalendarFilter($from, $until, type: ProgramType::ClassProgram, comingOnly: $comingOnly);
        $found = array_values(array_filter(AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar($filter, true, $page)), static fn (Session $session): bool => $session->canceled_at === null));

        return self::ownOf($context, $found, $this->rules);
    }

    /**
     * Of some sessions, the set's own: those that name one of its categories, in the order given.
     *
     * @param  SampleContext  $context  The load, with the set's categories.
     * @param  list<Session>  $sessions  The sessions.
     * @param  SessionRules  $rules  The categories each names.
     * @return list<Session>
     */
    public static function ownOf(SampleContext $context, array $sessions, SessionRules $rules): array
    {
        $categories = array_map(static fn (CategoryDetails $category): int => $category->key, array_values($context->categories));
        $sets = $rules->of($sessions);

        return array_values(array_filter($sessions, static fn (Session $session): bool => array_intersect($sets[$session->id]->categoryKeys ?? [], $categories) !== []));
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
