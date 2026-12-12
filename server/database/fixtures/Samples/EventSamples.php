<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\RecurrenceFrequency;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\CoursePictures;
use App\Services\Courses\Courses;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventPictures;
use App\Services\Events\EventRepeats;
use App\Services\Events\EventRepository;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\RecurrenceRule;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * The fourth chapter of the sample set: the events, about 38 a month, from the rows of
 * {@see SampleSetWords::EVENTS} as {@see EventPlan} places them, made through the events part as an admin
 * makes them.
 *
 * On the first load each event is made and published two weeks before it starts, with the clock at that
 * moment, or at the real now for one that starts later than two weeks from it. A row that is one run is
 * made by repeating its first event once; after its first, an event of any other row is started from the
 * one before it. A draft is never published and a private booking never is. A class is taught by the
 * set's class instructor as it is published, put on its course's list of instructors first, since a class
 * is never published with nobody teaching it (EVT-18); a run's repeats are taught by them too. The
 * instructors chapter names the set's teachers on some classes in their place ({@see InstructorSamples}). Single events are canceled or
 * moved, with their reasons, before they start; one work day is opened to everyone.
 *
 * A row with an event there already is not planned again. A later load adds, after the last event of each
 * repeated row, the events that have come inside the weeks ahead, published at the real now: a run by
 * repeating its last event, any other row by starting each from the one before it. The ones whose day has
 * passed since the last load are passed over; a run whose weeks have passed starts again at its first
 * event to come, from its last. Where the last is held in an area that is no longer the row's, the next is
 * made from the row instead, in the row's area.
 *
 * Two events open to everyone are given a picture as they are made, before they are published: a flat
 * colour drawn here, never a photograph ({@see PICTURES}). A class's picture is its course's, so the class
 * of the two gives its course the picture, where the course has none yet, and the general event keeps its
 * own. A picture the stored files cannot keep now is left out, as an item's is.
 */
final readonly class EventSamples implements SampleChapter
{
    /** How long before it starts an event is published. */
    private const string PUBLISHED_AHEAD = '-14 days';

    /** The most repeats of a row a later load looks through for the events to come, however long since the last load. */
    private const int MOST_STEPS = 1000;

    /** The roster number of the member who teaches each class as it is published. */
    public const int CLASS_INSTRUCTOR = 50;

    /** The rows whose event is given a picture as it is made, each a flat colour given by its red, green and blue. */
    public const array PICTURES = ['teachToSew' => [0xC2, 0x4E, 0x6B], 'miniMakerMarket' => [0x4A, 0x8F, 0x3C]];

    /**
     * @param  EventRepository  $repository  The events.
     * @param  EventRepeats  $repeats  Their repeats.
     * @param  SampleEventsFound  $found  The set's events there already.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  EventInstructors  $instructors  Who teaches a class as it is published.
     * @param  CourseInstructors  $courseInstructors  Its course's list of instructors, which they are put on first.
     * @param  Courses  $courses  The class's course.
     * @param  EventPictures  $pictures  Gives the general event its picture.
     * @param  CoursePictures  $coursePictures  Gives the class's course its picture.
     */
    public function __construct(
        private EventRepository $repository,
        private EventRepeats $repeats,
        private SampleEventsFound $found,
        private SettingsReader $settings,
        private EventInstructors $instructors,
        private CourseInstructors $courseInstructors,
        private Courses $courses,
        private EventPictures $pictures,
        private CoursePictures $coursePictures,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'events';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'events';
    }

    /**
     * Plan the events of each row that has none yet; nothing is made here.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $found = $this->found->byTitle($context->categories);
        $plan = (new EventPlan($context->zone))->plan($context->today(), $context->size->weeksBack, $context->size->weeksAhead);
        foreach ($plan as $row => $events) {
            if (! isset($found[SampleSetWords::EVENTS[$row]['title']])) {
                $context->planned[$row] = $events;
            }
        }

        return 0;
    }

    /**
     * Make each planned event at its moment, and give each its state.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $made = [];
        $states = [];
        foreach ($context->planned as $row => $events) {
            if ($events === []) {
                continue;
            }
            $details = SampleSetWords::EVENTS[$row];
            if (($details['run'] ?? false) === true) {
                $made[] = new SampleAction($this->publishedAt($context, $events[0]), $this->key(), fn (): int => $this->run($context, $row, $events));
            } else {
                foreach ($events as $place => $event) {
                    $made[] = new SampleAction($this->publishedAt($context, $event), $this->key(), fn (): int => $this->single($context, $row, $event, $place === 0 ? null : $events[$place - 1]));
                }
            }
            foreach ($events as $event) {
                $state = EventPlan::stateOf($details, $event->step);
                if ($state !== null && $state[0] !== 'draft') {
                    $at = $event->start()->modify('-2 days');
                    $states[] = new SampleAction($at > $context->now ? $context->now : max($at, $this->publishedAt($context, $event)), $this->key(), fn (): int => $this->stateOf($context, $row, $event, $state));
                }
            }
        }

        return [...$made, ...$states];
    }

    /**
     * Add, after the last event of each repeated row, the events that have come inside the weeks ahead.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $found = $this->found->byTitle($context->categories);
        $until = $context->now->modify('+'.($context->size->weeksAhead * 7).' days');
        $made = 0;
        foreach (SampleSetWords::EVENTS as $row => $details) {
            $every = $details['every'] ?? null;
            $existing = $found[$details['title']] ?? [];
            if ($every === null || $existing === [] || isset($context->planned[$row])) {
                continue;
            }
            $last = $existing[count($existing) - 1];
            $starts = [];
            $passed = false;
            $start = $last['start']->setTimezone($context->zone);
            for ($step = 1; $step <= self::MOST_STEPS; $step++) {
                $next = $every === 'lastOfMonth' ? self::lastWeekdayAfter($start, $step) : $start->modify('+'.($step * (int) $every).' weeks');
                if ($next >= $until) {
                    break;
                }
                if ($next <= $context->now) {
                    $passed = true;

                    continue;
                }
                $starts[] = $next;
            }
            if ($starts === []) {
                continue;
            }
            $previous = $last['event'];
            $previousStart = $start;
            // An event held in an area that is no longer the row's, retired or replaced since, is no event to
            // start from: the next is made from the row, in the row's area as this load found it.
            $firstArea = self::firstAreaOf($details);
            $anew = is_string($firstArea) && ($this->repository->firstAreasOf([$previous])[$previous->id] ?? null) !== $context->areas[$firstArea]->key;
            if (($details['run'] ?? false) === true) {
                if ($passed || $anew) {
                    // The weeks since the last load have passed, or its area is gone: the run starts again at the first event to come.
                    $previousStart = array_shift($starts);
                    $previous = $this->make($context, $details, $anew ? null : $previous, self::spans($previousStart, $details), true);
                    $made++;
                    if ($starts === []) {
                        continue;
                    }
                }
                $repeated = $this->repeatEvery($previous, $previousStart, $every === 'lastOfMonth' ? $every : (int) $every, count($starts));
                $made += count(self::made($repeated, $details['title']));

                continue;
            }
            foreach ($starts as $next) {
                $previous = $this->make($context, $details, $anew ? null : $previous, self::spans($next, $details), true);
                $anew = false;
                $made++;
            }
        }

        return $made;
    }

    /**
     * Make a row that is one run: its first event, then its repeats.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $row  The row.
     * @param  list<PlannedEvent>  $events  Its events, its first first.
     */
    private function run(SampleContext $context, string $row, array $events): int
    {
        $details = SampleSetWords::EVENTS[$row];
        $first = $this->make($context, $details, null, $events[0]->meetings, true);
        $context->events[$row.':'.$events[0]->step] = $first;
        if (count($events) === 1) {
            return 1;
        }
        $every = $details['every'] ?? 1;
        $repeated = self::made($this->repeatEvery($first, $events[0]->meetings[0][0]->setTimezone($context->zone), $every === 'lastOfMonth' ? $every : (int) $every, count($events) - 1), (string) $details['title']);
        foreach ($repeated as $place => $event) {
            $context->events[$row.':'.$events[$place + 1]->step] = $event;
        }

        return 1 + count($repeated);
    }

    /**
     * Repeat an event as a row says: every so many weeks on its weekday, or each month on the last such weekday.
     *
     * @param  Event  $event  The event, its run's last.
     * @param  \DateTimeImmutable  $start  Its first meeting, where the organization is.
     * @param  int|string  $every  The weeks between, or `lastOfMonth`.
     * @param  int  $times  How many repeats, the event not counted.
     * @return list<Event>|Refusal
     */
    private function repeatEvery(Event $event, \DateTimeImmutable $start, int|string $every, int $times): array|Refusal
    {
        if ($every === 'lastOfMonth') {
            $weekday = RecurrenceRule::WEEKDAYS[(int) $start->format('N') - 1];

            return $this->repeats->repeat($event, RecurrenceFrequency::Monthly, 1, ['-1'.$weekday], [], $times + 1, null);
        }

        return $this->repeats->repeat($event, RecurrenceFrequency::Weekly, (int) $every, [], [], $times + 1, null);
    }

    /**
     * Make one event of a row that is no run, from the one before it where there is one.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $row  The row.
     * @param  PlannedEvent  $event  The event.
     * @param  ?PlannedEvent  $before  The row's event before it; null for its first.
     */
    private function single(SampleContext $context, string $row, PlannedEvent $event, ?PlannedEvent $before): int
    {
        $details = SampleSetWords::EVENTS[$row];
        $state = EventPlan::stateOf($details, $event->step);
        $previous = $before === null ? null : ($context->events[$row.':'.$before->step] ?? null);
        $context->events[$row.':'.$event->step] = $this->make($context, $details, $previous, $event->meetings, $state === null || $state[0] !== 'draft', $previous === null ? (self::PICTURES[$row] ?? null) : null);

        return 1;
    }

    /**
     * Give an event its state: canceled or moved with its reason, or opened to everyone.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $row  The row.
     * @param  PlannedEvent  $planned  The event as planned.
     * @param  list<string|int>  $state  Its state, as the row gives it.
     *
     * @throws \LogicException When the events part refuses it.
     */
    private function stateOf(SampleContext $context, string $row, PlannedEvent $planned, array $state): int
    {
        $event = $context->events[$row.':'.$planned->step] ?? null;
        if ($event === null) {
            return 0;
        }
        $title = (string) SampleSetWords::EVENTS[$row]['title'];
        $answer = match ($state[0]) {
            'canceled' => $this->repository->cancel($event, (string) $state[1]),
            'moved' => $this->moved($context, $event, $row, $planned, (string) $state[1]),
            'forEveryone' => $this->repository->change($event, new EventInput(['whoCanCome', 'pricingLevels'], audience: EventAudience::Everyone, ageLines: $this->linesOf($event), pricingLevels: array_map(fn (PricingLevelInput $level): PricingLevelInput => $level->withPrices($level->memberPrice, $this->money(0), $level->materialsFee), $this->repository->getDetails($event)->pricingLevels))),
            default => $event,
        };
        self::made($answer, $title);

        return 0;
    }

    /**
     * Move an event to its meetings once moved, in the same place, with a reason.
     *
     * @param  SampleContext  $context  The load.
     * @param  Event  $event  The event.
     * @param  string  $row  Its row.
     * @param  PlannedEvent  $planned  It, as planned.
     * @param  string  $reason  Why.
     */
    private function moved(SampleContext $context, Event $event, string $row, PlannedEvent $planned, string $reason): Event|Refusal
    {
        $meetings = $this->repository->meetingsOf([$event])[$event->id] ?? [];
        $moved = $planned->movedMeetings ?? $planned->meetings;
        $details = SampleSetWords::EVENTS[$row];
        $inputs = array_map(static fn (EventMeeting $meeting, array $span): MeetingInput => new MeetingInput($meeting->public_id, $span[0], $span[1], self::areasOf($context, $details, $span[0])), $meetings, array_slice($moved, 0, count($meetings)));

        return $this->repository->schedule($event, new EventSchedule($inputs, $this->place($context, $details), $reason));
    }

    /**
     * Make one event, from the one before it where one is given, and publish it unless it is a draft or
     * private.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  Its row.
     * @param  ?Event  $previous  The event it is started from; null to make it from its row.
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  Its meetings.
     * @param  bool  $publish  Whether it is published, where it is not private.
     * @param  ?list<int>  $colour  The colour of the picture it, or a class's course, is given before it is published, as red, green and blue; null for none.
     *
     * @throws \LogicException When the events part refuses it.
     */
    private function make(SampleContext $context, array $details, ?Event $previous, array $meetings, bool $publish, ?array $colour = null): Event
    {
        $title = (string) $details['title'];
        $times = array_map(static fn (array $span): MeetingInput => new MeetingInput(null, $span[0], $span[1], self::areasOf($context, $details, $span[0])), $meetings);
        $event = self::made($previous === null
            ? $this->repository->create($this->input($context, $details), null, $this->place($context, $details), $times)
            : $this->repository->create(new EventInput([]), $previous, null, $times), $title);
        if ($colour !== null && $event->course_id === null) {
            $this->pictures->set($event, self::flat($colour));
        } elseif ($colour !== null && $this->coursePictures->of([$event->course_id]) === []) {
            $course = $this->courses->record(($this->courses->getByKeys([$event->course_id])[$event->course_id] ?? throw new \LogicException('A class names a course on record.'))->id);
            if ($course !== null) {
                $this->coursePictures->set($course, self::flat($colour));
            }
        }
        if ($publish && ! $event->private) {
            $this->taught($context, $event, $title);
            $event = self::made($this->repository->publish($event), $title);
        }

        return $event;
    }

    /**
     * Name the set's class instructor on a class about to be published, put on its course's list of
     * instructors first. A general event is left as it is.
     *
     * @param  SampleContext  $context  The load.
     * @param  Event  $event  The event.
     * @param  string  $title  Its title, for the error.
     *
     * @throws \LogicException When the set has no such member, or the courses or events part refuses them.
     */
    private function taught(SampleContext $context, Event $event, string $title): void
    {
        if ($event->course_id === null) {
            return;
        }
        $teacher = $context->people[self::CLASS_INSTRUCTOR] ?? throw new \LogicException('The sample set has no class instructor.');
        $details = $this->courses->getByKeys([$event->course_id])[$event->course_id] ?? null;
        $course = $details === null ? null : $this->courses->record($details->id);
        $listed = $course === null ? null : $this->courseInstructors->add(null, $course, $teacher);
        $named = $listed instanceof Refusal ? $listed : $this->instructors->set($event, [$teacher]);
        if ($named instanceof Refusal) {
            throw new \LogicException("The sample class {$title} refused its instructor: {$named->devMessage}");
        }
    }

    /**
     * The facts of a row's first event, as an admin sends them.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  The row.
     */
    private function input(SampleContext $context, array $details): EventInput
    {
        $course = $details['course'] ?? null;
        $registration = EventRegistration::from((string) $details['registration']);
        $sent = ['registration'];
        $values = ['registration' => $registration];
        if (is_string($course)) {
            $sent[] = 'courseId';
            $values['courseId'] = $context->courses[$course]->id;
        } else {
            $sent = [...$sent, 'title', 'categoryIds', 'whoCanCome'];
            $values['title'] = (string) $details['title'];
            $values['categoryIds'] = [$context->categories[(string) $details['category']]->id];
            $audience = (string) ($details['audience'] ?? 'everyone');
            $values['audience'] = $audience === 'private' ? EventAudience::Members : EventAudience::from($audience);
            $values['ageLines'] = [];
            if ($audience === 'private') {
                $sent[] = 'private';
                $values['private'] = true;
            }
        }
        if (is_string($details['note'] ?? null)) {
            $sent[] = 'note';
            $values['note'] = $details['note'];
        }
        if (! is_string($course) && is_string($details['description'] ?? null)) {
            $sent[] = 'description';
            $values['description'] = $details['description'];
        }
        // A class is sent none of its course's pricing levels and seats: it reads them from its course.
        $levels = SampleSetWords::EVENT_LEVELS[(string) array_search($details, SampleSetWords::EVENTS, true)] ?? null;
        if (! is_string($course) && (is_int($details['member'] ?? null) || $levels !== null)) {
            $sent[] = 'pricingLevels';
            $values['pricingLevels'] = CourseSamples::levelsOf($levels ?? [[null, null, (int) $details['member'], is_int($details['nonmember'] ?? null) ? $details['nonmember'] : null, null, null]], $this->money(0)->currency);
        }
        if (! is_string($course) && (array_key_exists('seats', $details) || $registration === EventRegistration::Here)) {
            $sent[] = 'seats';
            $values['seats'] = is_int($details['seats'] ?? null) ? $details['seats'] : null;
        }
        if (! is_string($course) && isset($details['online'])) {
            $sent[] = 'agreementsAsked';
            $values['agreementsAsked'] = false;
        }

        return new EventInput(...[...$values, 'sent' => $sent]);
    }

    /**
     * A general event's age lines as a change sends them, so that a change of who it is for keeps them.
     *
     * @param  Event  $event  The event.
     * @return list<array{fromAge: int, line: AgeLine}>
     */
    private function linesOf(Event $event): array
    {
        $lines = [];
        foreach ($this->repository->rulesOf($event)->whoCanCome->ageLines->all() as $fromAge => $line) {
            $lines[] = ['fromAge' => $fromAge, 'line' => $line];
        }

        return $lines;
    }

    /**
     * Where a row's events are: an area, online, or a place elsewhere.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  The row.
     */
    private function place(SampleContext $context, array $details): EventPlaceInput
    {
        return match (true) {
            isset($details['online']) => new EventPlaceInput(EventPlaceType::Online, onlineLink: (string) $details['online']),
            isset($details['elsewhere']) => new EventPlaceInput(EventPlaceType::Elsewhere, words: (string) $details['elsewhere']),
            default => new EventPlaceInput(EventPlaceType::Area),
        };
    }

    /**
     * The key of the area a row's events are placed in on the calendar: its first part's, else its one
     * area's; null for a row online or elsewhere.
     *
     * @param  array<string, mixed>  $details  The row.
     */
    private static function firstAreaOf(array $details): ?string
    {
        $parts = $details['parts'] ?? null;
        $first = is_array($parts) ? (array_values($parts)[0] ?? null) : null;
        $area = is_array($first) ? ($first[0] ?? null) : ($details['area'] ?? null);

        return is_string($area) ? $area : null;
    }

    /**
     * The areas a row's meeting is held in (EVT-25): its parts, each an area held from so many minutes after
     * the meeting starts until so many, where the row names them, else its one area for the whole meeting;
     * none for a row online or elsewhere.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  The row.
     * @param  \DateTimeImmutable  $start  The meeting's start.
     * @return list<MeetingAreaInput>
     */
    private static function areasOf(SampleContext $context, array $details, \DateTimeImmutable $start): array
    {
        if (isset($details['online']) || isset($details['elsewhere'])) {
            return [];
        }
        $parts = $details['parts'] ?? null;
        if (! is_array($parts)) {
            return [new MeetingAreaInput($context->areas[(string) $details['area']]->id)];
        }

        return array_values(array_map(static fn (array $part): MeetingAreaInput => new MeetingAreaInput(
            $context->areas[(string) $part[0]]->id,
            $start->modify('+'.(int) $part[1].' minutes'),
            $start->modify('+'.(int) $part[2].' minutes'),
        ), $parts));
    }

    /**
     * The moment an event is made and published: two weeks before it starts, no earlier than the walk
     * and no later than the real now.
     *
     * @param  SampleContext  $context  The load.
     * @param  PlannedEvent  $event  The event.
     */
    private function publishedAt(SampleContext $context, PlannedEvent $event): \DateTimeImmutable
    {
        $at = $event->start()->modify(self::PUBLISHED_AHEAD);

        return $at > $context->now ? $context->now : max($at, $context->walkStart);
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  Minor units.
     */
    private function money(int $amount): Money
    {
        return new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
    }

    /**
     * The meetings of an event of a row that starts at a moment.
     *
     * @param  \DateTimeImmutable  $start  The first meeting's start, where the organization is.
     * @param  array<string, mixed>  $details  The row.
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     */
    private static function spans(\DateTimeImmutable $start, array $details): array
    {
        $minutes = is_int($details['minutes'] ?? null) ? $details['minutes'] : 120;
        $spans = [];
        for ($meeting = 0; $meeting < (is_int($details['meetings'] ?? null) ? $details['meetings'] : 1); $meeting++) {
            $begins = $start->modify("+{$meeting} weeks");
            $spans[] = [$begins, $begins->modify("+{$minutes} minutes")];
        }

        return $spans;
    }

    /**
     * The same weekday at the same time some months on, the last such weekday of its month.
     *
     * @param  \DateTimeImmutable  $start  A start on the last such weekday of its month.
     * @param  int  $months  How many months on.
     */
    private static function lastWeekdayAfter(\DateTimeImmutable $start, int $months): \DateTimeImmutable
    {
        $weekday = (int) $start->format('N');
        $last = $start->modify('first day of this month')->modify("+{$months} months")->modify('last day of this month');

        return $last->modify('-'.(((int) $last->format('N') - $weekday + 7) % 7).' days');
    }

    /**
     * What the events part made; stops the load for a refusal, naming the event.
     *
     * @template TMade of Event|list<Event>
     *
     * @param  TMade|Refusal  $made  The answer.
     * @param  string  $title  The event's title.
     * @return TMade
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function made(Event|array|Refusal $made, string $title): Event|array
    {
        if ($made instanceof Refusal) {
            throw new \LogicException("The sample event {$title} was refused: {$made->message}");
        }

        return $made;
    }

    /**
     * A picture of one flat colour, drawn here as a PNG of 320 by 180.
     *
     * @param  list<int>  $colour  Its red, green and blue.
     */
    private static function flat(array $colour): \SplFileObject
    {
        [$width, $height] = [320, 180];
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $row = "\0".str_repeat(pack('C3', ...$colour), $width);
        $picture = new \SplTempFileObject;
        $picture->fwrite("\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat($row, $height))).$chunk('IEND', ''));
        $picture->rewind();

        return $picture;
    }
}
