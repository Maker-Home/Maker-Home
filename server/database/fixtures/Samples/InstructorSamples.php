<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Events\EventType;
use App\Models\Events\Event;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\EventChangeRequests\ClassSignUps;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventLinks;
use App\Services\Events\EventLists;
use App\Services\Events\EventRepository;
use App\Services\Events\EventRules;
use App\Services\People\PersonPhotos;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Events\CalendarFilter;
use App\Support\Events\EventCategoryDetails;
use App\Support\Events\EventLinkInput;
use App\Support\Refusal;

/**
 * Who teaches some of the sample classes (docs/design.md EVT-11, POR-12), set through the events part as an
 * admin sets it, at the real now: the next class to come is taught by the first sample member who signs
 * in, with the second beside them; a later one by the third, the first of them that somebody is signed up
 * for and that has not started where one is, so a request of theirs to move it waits for an admin and has
 * a meeting to move ({@see EventChangeRequestSamples}); and the last class that ended in the
 * past days by the first again, so their menu offers Teaching with a class coming and one whose attendance
 * is still to be submitted. A class that names an instructor already, besides the set's class instructor
 * who teaches each as it is published ({@see EventSamples}), is left as it is, and a person who
 * teaches a class to come already is given none more, so a second load on the same day adds nothing. Each
 * person is first put on the list of instructors of the class's course, as a class's instructors come from
 * it (CERT-11). Each person named on a load who has not given a photo is given one where a
 * store of files is in use, so a class's page shows it beside their name. Only the set's own classes, those
 * that name one of its categories, are looked at, so a class something else made is left as it is. The
 * next class the first of them teaches lists three links of its own, their slides, a video and plans, where
 * it lists none yet (EVT-11).
 */
final readonly class InstructorSamples implements SampleChapter
{
    /** The roster numbers of the sample members who teach, each a member who signs in. */
    private const array TEACHERS = [0, 1, 2];

    /** The links the instructor of the next class sets for it: each title and web address. */
    private const array LINKS = [
        ['Slides for this class', 'https://slides.example.com/class/intro-slides'],
        ['Technique video', 'https://video.example.com/watch/class-technique'],
        ['Practice project plans', 'https://files.example.com/class/practice-project.pdf'],
    ];

    /** How many days back the last class that ended is looked for. */
    private const int DAYS_BACK = 10;

    /** How many days ahead the classes to come are looked for. */
    private const int DAYS_AHEAD = 60;

    /**
     * @param  EventLists  $lists  The calendar, for the classes.
     * @param  EventRepository  $repository  Each class's meetings.
     * @param  EventInstructors  $instructors  Who teaches each.
     * @param  Courses  $courses  Each class's course.
     * @param  CourseInstructors  $courseInstructors  Each course's list of instructors.
     * @param  PersonPhotos  $photos  The photo each gives.
     * @param  ClassSignUps  $signUps  Which classes somebody is signed up for.
     * @param  EventRules  $rules  The categories each class names.
     * @param  EventLinks  $links  The links of the next class the first sample member teaches.
     */
    public function __construct(
        private EventLists $lists,
        private EventRepository $repository,
        private EventInstructors $instructors,
        private Courses $courses,
        private CourseInstructors $courseInstructors,
        private PersonPhotos $photos,
        private ClassSignUps $signUps,
        private EventRules $rules,
        private EventLinks $links,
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
        $coming = array_values(array_filter($this->classes($context, $today, self::DAYS_AHEAD, true), fn (Event $event): bool => ! $this->repository->isOver($this->repository->meetingsOf([$event])[$event->id] ?? [])));
        $ended = array_values(array_filter($this->classes($context, $context->dayOf($context->now->modify('-'.self::DAYS_BACK.' days')), self::DAYS_BACK, false), fn (Event $event): bool => $this->repository->isOver($this->repository->meetingsOf([$event])[$event->id] ?? [])));
        $made = 0;
        $named = [];
        // The later classes: those somebody is signed up for that have not started first, then the others
        // somebody is signed up for, then the rest, each group in the order of its first meeting.
        $later = array_slice($coming, 1);
        $signedUp = $this->signUps->signedUpAt(array_map(static fn (Event $event): int => $event->id, $later));
        $meetings = $this->repository->meetingsOf($later);
        $rank = static fn (Event $event): int => ! in_array($event->id, $signedUp, true) ? 2 : ((($meetings[$event->id] ?? [])[0] ?? null)?->starts_at->toDateTimeImmutable() > $context->now ? 0 : 1);
        $later = [...array_filter($later, static fn (Event $event): bool => $rank($event) === 0), ...array_filter($later, static fn (Event $event): bool => $rank($event) === 1), ...array_filter($later, static fn (Event $event): bool => $rank($event) === 2)];
        foreach ([[$coming, [$teachers[0], $teachers[1]], $teachers[0]], [$later, [$teachers[2]], $teachers[2]], [array_reverse($ended), [$teachers[0]], $teachers[0]]] as [$classes, $people, $unlessTeaching]) {
            $rows = $this->name($classes, $people, $unlessTeaching, $context->people[EventSamples::CLASS_INSTRUCTOR] ?? null);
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
     * @param  list<Event>  $classes  The classes to come, the first first.
     * @param  Person  $teacher  The person whose class is given them.
     * @return int How many rows were made.
     */
    private function linked(array $classes, Person $teacher): int
    {
        $taught = $this->instructors->of($classes);
        foreach ($classes as $class) {
            if (! in_array($teacher->id, array_map(static fn (Person $person): int => $person->id, $taught[$class->id] ?? []), true)) {
                continue;
            }
            if (($this->links->of([$class->id])[$class->id] ?? []) !== []) {
                return 0;
            }
            $links = array_map(static fn (array $link): EventLinkInput => new EventLinkInput(...$link), self::LINKS);
            $set = $this->links->set($class, $links);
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
     * @param  list<Event>  $classes  The classes, the one to name first.
     * @param  list<Person>  $people  Who teaches it.
     * @param  Person  $unlessTeaching  A person who, teaching one of the classes already, is given none more.
     * @param  ?Person  $classInstructor  The set's class instructor, who is taken off; null where the load has none.
     * @return int How many rows were made.
     */
    private function name(array $classes, array $people, Person $unlessTeaching, ?Person $classInstructor): int
    {
        $taught = $this->instructors->of($classes);
        // Named on one already, read from who is named and not from whether they reach it now: a class
        // ended some days ago and never submitted is closed to its instructors, and they are named on it all the same.
        foreach ($taught as $named) {
            if (in_array($unlessTeaching->id, array_map(static fn (Person $person): int => $person->id, $named), true)) {
                return 0;
            }
        }
        foreach ($classes as $class) {
            if (array_filter($taught[$class->id] ?? [], static fn (Person $person): bool => $person->id !== $classInstructor?->id) !== []) {
                continue;
            }
            $this->onCourseList($class, $people);
            $set = $this->instructors->set($class, $people);
            if ($set instanceof Refusal) {
                throw new \LogicException('A sample class refused its instructors: '.$set->devMessage);
            }

            return count($people);
        }

        return 0;
    }

    /**
     * Put some people on the list of instructors of a class's course, as an admin adds them on the
     * course's page, so they may be named on the class (CERT-11). One on it already is left as they are.
     *
     * @param  Event  $class  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function onCourseList(Event $class, array $people): void
    {
        $details = $class->course_id === null ? null : ($this->courses->getByKeys([$class->course_id])[$class->course_id] ?? null);
        $course = $details === null ? null : $this->courses->record($details->id);
        if ($course === null) {
            return;
        }
        foreach ($people as $person) {
            $added = $this->courseInstructors->add(null, $course, $person);
            if ($added instanceof Refusal) {
                throw new \LogicException('A sample course refused an instructor: '.$added->devMessage);
            }
        }
    }

    /**
     * The published classes not canceled with a meeting that starts on some days, in the order of that
     * meeting.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  int  $days  How many days after it the last is.
     * @param  bool  $comingOnly  Whether only classes with a meeting still to end are kept.
     * @return list<Event>
     */
    private function classes(SampleContext $context, string $from, int $days, bool $comingOnly): array
    {
        $until = $context->dayOf($context->morningOf($from)->modify('+'.$days.' days'));
        $filter = new CalendarFilter($from, $until, type: EventType::ClassOfCourse, comingOnly: $comingOnly);
        $found = array_values(array_filter(AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar($filter, true, $page)), static fn (Event $event): bool => $event->canceled_at === null));

        return self::ownOf($context, $found, $this->rules);
    }

    /**
     * Of some events, the set's own: those that name one of its categories, in the order given.
     *
     * @param  SampleContext  $context  The load, with the set's categories.
     * @param  list<Event>  $events  The events.
     * @param  EventRules  $rules  The categories each names.
     * @return list<Event>
     */
    public static function ownOf(SampleContext $context, array $events, EventRules $rules): array
    {
        $categories = array_map(static fn (EventCategoryDetails $category): int => $category->key, array_values($context->categories));
        $sets = $rules->of($events);

        return array_values(array_filter($events, static fn (Event $event): bool => array_intersect($sets[$event->id]->categoryKeys ?? [], $categories) !== []));
    }
}
