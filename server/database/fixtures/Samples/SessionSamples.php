<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\RecurrenceFrequency;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\ProgramPictures;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepeats;
use App\Services\Sessions\SessionRepository;
use App\Support\Memberships\Money;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\RecurrenceRule;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimesInput;
use App\Support\System\SystemSettings;

/**
 * The fourth chapter of the sample set: the sessions, about 38 a month, from the rows of
 * {@see SampleSetWords::SESSIONS} as {@see SessionPlan} places them, made through the events part as an admin
 * makes them.
 *
 * On the first load each session is made and published two weeks before it starts, with the clock at that
 * moment, or at the real now for one that starts later than two weeks from it. A row that is one run is
 * made by repeating its first session once; after its first, a session of any other row is started from the
 * one before it. A draft is never published and a private booking never is. A session is taught by the
 * set's class instructor as it is published, put on its program's list of instructors first, since a class
 * is never published with nobody teaching it (EVT-18); a run's repeats are taught by them too. The
 * instructors chapter names the set's teachers on some classes in their place ({@see InstructorSamples}). Single sessions are canceled or
 * moved, with their reasons, before they start; one work day is opened to everyone.
 *
 * A row with a session there already is not planned again. A later load adds, after the last session of each
 * repeated row, the sessions that have come inside the weeks ahead, published at the real now: a run by
 * repeating its last session, any other row by starting each from the one before it. The ones whose day has
 * passed since the last load are passed over; a run whose weeks have passed starts again at its first
 * session to come, from its last. Where the last is held in an area that is no longer the row's, the next is
 * made from the row instead, in the row's area.
 *
 * Two sessions open to everyone are given a picture as they are made, before they are published: a flat
 * colour drawn here, never a photograph ({@see PICTURES}). A session's picture is its program's, so each gives
 * its program the picture, where the program has none yet. A picture the stored files cannot keep now is left out, as an item's is.
 */
final readonly class SessionSamples implements SampleChapter
{
    /** How long before it starts a session is published. */
    private const string PUBLISHED_AHEAD = '-14 days';

    /** The most repeats of a row a later load looks through for the sessions to come, however long since the last load. */
    private const int MOST_STEPS = 1000;

    /** The roster number of the member who teaches each class as it is published. */
    public const int CLASS_INSTRUCTOR = 50;

    /** The rows whose session is given a picture as it is made, each a flat colour given by its red, green and blue. */
    public const array PICTURES = ['teachToSew' => [0xC2, 0x4E, 0x6B], 'miniMakerMarket' => [0x4A, 0x8F, 0x3C]];

    /**
     * @param  SessionRepository  $repository  The sessions.
     * @param  SessionRepeats  $repeats  Their repeats.
     * @param  SampleSessionsFound  $found  The set's sessions there already.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  SessionInstructors  $instructors  Who teaches a class as it is published.
     * @param  ProgramInstructors  $programInstructors  Its program's list of instructors, which they are put on first.
     * @param  Programs  $programs  The class's program.
     * @param  ProgramPictures  $programPictures  Gives a session's program its picture.
     */
    public function __construct(
        private SessionRepository $repository,
        private SessionRepeats $repeats,
        private SampleSessionsFound $found,
        private SettingsReader $settings,
        private SessionInstructors $instructors,
        private ProgramInstructors $programInstructors,
        private Programs $programs,
        private ProgramPictures $programPictures,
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
     * Plan the sessions of each row that has none yet; nothing is made here.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $found = $this->found->byTitle($context->categories);
        $plan = (new SessionPlan($context->zone))->plan($context->today(), $context->size->weeksBack, $context->size->weeksAhead);
        foreach ($plan as $row => $sessions) {
            if (! isset($found[SampleSetWords::SESSIONS[$row]['title']])) {
                $context->planned[$row] = $sessions;
            }
        }

        return 0;
    }

    /**
     * Make each planned session at its moment, and give each its state.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $made = [];
        $states = [];
        foreach ($context->planned as $row => $sessions) {
            if ($sessions === []) {
                continue;
            }
            $details = SampleSetWords::SESSIONS[$row];
            if (($details['run'] ?? false) === true) {
                $made[] = new SampleAction($this->publishedAt($context, $sessions[0]), $this->key(), fn (): int => $this->run($context, $row, $sessions));
            } else {
                foreach ($sessions as $place => $session) {
                    $made[] = new SampleAction($this->publishedAt($context, $session), $this->key(), fn (): int => $this->single($context, $row, $session, $place === 0 ? null : $sessions[$place - 1]));
                }
            }
            foreach ($sessions as $session) {
                $state = SessionPlan::stateOf($details, $session->step);
                if ($state !== null && $state[0] !== 'draft') {
                    $at = $session->start()->modify('-2 days');
                    $states[] = new SampleAction($at > $context->now ? $context->now : max($at, $this->publishedAt($context, $session)), $this->key(), fn (): int => $this->stateOf($context, $row, $session, $state));
                }
            }
        }

        return [...$made, ...$states];
    }

    /**
     * Add, after the last session of each repeated row, the sessions that have come inside the weeks ahead.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $found = $this->found->byTitle($context->categories);
        $until = $context->now->modify('+'.($context->size->weeksAhead * 7).' days');
        $made = 0;
        foreach (SampleSetWords::SESSIONS as $row => $details) {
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
            // A session held in an area that is no longer the row's, retired or replaced since, is no session to
            // start from: the next is made from the row, in the row's area as this load found it.
            $firstArea = self::firstAreaOf($details);
            $anew = is_string($firstArea) && ($this->repository->firstAreasOf([$previous])[$previous->id] ?? null) !== $context->areas[$firstArea]->key;
            if (($details['run'] ?? false) === true) {
                if ($passed || $anew) {
                    // The weeks since the last load have passed, or its area is gone: the run starts again at the first session to come.
                    $previousStart = array_shift($starts);
                    $previous = $this->make($context, $details, $anew ? null : $previous, self::span($previousStart, $details), true);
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
                $previous = $this->make($context, $details, $anew ? null : $previous, self::span($next, $details), true);
                $anew = false;
                $made++;
            }
        }

        return $made;
    }

    /**
     * Make a row that is one run: its first session, then its repeats.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $row  The row.
     * @param  list<PlannedSession>  $sessions  Its sessions, its first first.
     */
    private function run(SampleContext $context, string $row, array $sessions): int
    {
        $details = SampleSetWords::SESSIONS[$row];
        $first = $this->make($context, $details, null, $sessions[0]->span, true);
        $context->sessions[$row.':'.$sessions[0]->step] = $first;
        if (count($sessions) === 1) {
            return 1;
        }
        $every = $details['every'] ?? 1;
        $repeated = self::made($this->repeatEvery($first, $sessions[0]->span[0]->setTimezone($context->zone), $every === 'lastOfMonth' ? $every : (int) $every, count($sessions) - 1), (string) $details['title']);
        foreach ($repeated as $place => $session) {
            $context->sessions[$row.':'.$sessions[$place + 1]->step] = $session;
        }

        return 1 + count($repeated);
    }

    /**
     * Repeat a session as a row says: every so many weeks on its weekday, or each month on the last such weekday.
     *
     * @param  Session  $session  The session, its run's last.
     * @param  \DateTimeImmutable  $start  Its start, where the organization is.
     * @param  int|string  $every  The weeks between, or `lastOfMonth`.
     * @param  int  $times  How many repeats, the session not counted.
     * @return list<Session>|Refusal
     */
    private function repeatEvery(Session $session, \DateTimeImmutable $start, int|string $every, int $times): array|Refusal
    {
        if ($every === 'lastOfMonth') {
            $weekday = RecurrenceRule::WEEKDAYS[(int) $start->format('N') - 1];

            return $this->repeats->repeat($session, RecurrenceFrequency::Monthly, 1, ['-1'.$weekday], [], $times + 1, null);
        }

        return $this->repeats->repeat($session, RecurrenceFrequency::Weekly, (int) $every, [], [], $times + 1, null);
    }

    /**
     * Make one session of a row that is no run, from the one before it where there is one.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $row  The row.
     * @param  PlannedSession  $session  The session.
     * @param  ?PlannedSession  $before  The row's session before it; null for its first.
     */
    private function single(SampleContext $context, string $row, PlannedSession $session, ?PlannedSession $before): int
    {
        $details = SampleSetWords::SESSIONS[$row];
        $state = SessionPlan::stateOf($details, $session->step);
        $previous = $before === null ? null : ($context->sessions[$row.':'.$before->step] ?? null);
        $context->sessions[$row.':'.$session->step] = $this->make($context, $details, $previous, $session->span, $state === null || $state[0] !== 'draft', $previous === null ? (self::PICTURES[$row] ?? null) : null);

        return 1;
    }

    /**
     * Give a session its state: canceled or moved with its reason, or opened to everyone.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $row  The row.
     * @param  PlannedSession  $planned  The session as planned.
     * @param  list<string|int>  $state  Its state, as the row gives it.
     *
     * @throws \LogicException When the events part refuses it.
     */
    private function stateOf(SampleContext $context, string $row, PlannedSession $planned, array $state): int
    {
        $session = $context->sessions[$row.':'.$planned->step] ?? null;
        if ($session === null) {
            return 0;
        }
        $title = (string) SampleSetWords::SESSIONS[$row]['title'];
        $answer = match ($state[0]) {
            'canceled' => $this->repository->cancel($session, (string) $state[1]),
            'moved' => $this->moved($context, $session, $row, $planned, (string) $state[1]),
            default => $session,
        };
        self::made($answer, $title);

        return 0;
    }

    /**
     * Move a session to its start and end once moved, in the same place, with a reason.
     *
     * @param  SampleContext  $context  The load.
     * @param  Session  $session  The session.
     * @param  string  $row  Its row.
     * @param  PlannedSession  $planned  It, as planned.
     * @param  string  $reason  Why.
     */
    private function moved(SampleContext $context, Session $session, string $row, PlannedSession $planned, string $reason): Session|Refusal
    {
        $moved = $planned->movedSpan ?? $planned->span;
        $details = SampleSetWords::SESSIONS[$row];

        return $this->repository->schedule($session, SessionSchedule::whole(new SessionTimesInput($moved[0], $moved[1], self::areasOf($context, $details, $moved[0])), $this->place($context, $details), $reason));
    }

    /**
     * Make one session, from the one before it where one is given, and publish it unless it is a draft or
     * private.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  Its row.
     * @param  ?Session  $previous  The session it is started from; null to make it from its row.
     * @param  array{0: \DateTimeImmutable, 1: \DateTimeImmutable}  $span  Its start and end.
     * @param  bool  $publish  Whether it is published, where it is not private.
     * @param  ?list<int>  $colour  The colour of the picture it, or a class's program, is given before it is published, as red, green and blue; null for none.
     *
     * @throws \LogicException When the events part refuses it.
     */
    private function make(SampleContext $context, array $details, ?Session $previous, array $span, bool $publish, ?array $colour = null): Session
    {
        $title = (string) $details['title'];
        $times = new SessionTimesInput($span[0], $span[1], self::areasOf($context, $details, $span[0]));
        if ($previous === null) {
            [$program, $input] = $this->input($context, $details);
            $made = $this->repository->create($program, $input, null, $this->place($context, $details), $times);
        } else {
            $made = $this->repository->create($this->programs->getByKeys([$previous->program_id])[$previous->program_id] ?? throw new \LogicException('A session names a program on record.'), new SessionInput([]), $previous, null, $times);
        }
        $session = self::made($made, $title);
        if ($colour !== null && $this->programPictures->of([$session->program_id]) === []) {
            $program = $this->programs->record(($this->programs->getByKeys([$session->program_id])[$session->program_id] ?? throw new \LogicException('A session names a program on record.'))->id);
            if ($program !== null) {
                $this->programPictures->set($program, self::flat($colour));
            }
        }
        if ($publish && ! $session->private) {
            $this->taught($context, $session, $title);
            $session = self::made($this->repository->publish($session), $title);
        }

        return $session;
    }

    /**
     * Name the set's class instructor on a session of a class about to be published, put on its program's
     * list of instructors first. A session of an event is left as it is.
     *
     * @param  SampleContext  $context  The load.
     * @param  Session  $session  The session.
     * @param  string  $title  Its title, for the error.
     *
     * @throws \LogicException When the set has no such member, or the programs or events part refuses them.
     */
    private function taught(SampleContext $context, Session $session, string $title): void
    {
        $details = $this->programs->getByKeys([$session->program_id])[$session->program_id] ?? null;
        if ($details === null || ! $details->isClass()) {
            return;
        }
        $teacher = $context->people[self::CLASS_INSTRUCTOR] ?? throw new \LogicException('The sample set has no class instructor.');
        $program = $this->programs->record($details->id);
        $listed = $program === null ? null : $this->programInstructors->add(null, $program, $teacher);
        $named = $listed instanceof Refusal ? $listed : $this->instructors->set($session, [$teacher]);
        if ($named instanceof Refusal) {
            throw new \LogicException("The sample class {$title} refused its instructor: {$named->devMessage}");
        }
    }

    /**
     * What a row's first session is sent: its program, how a person comes, whether it is private and its
     * note. A row that names no program is a session of a program of type event named by its title, made
     * from the row the first time it is met.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  The row.
     * @return array{0: ProgramDetails, 1: SessionInput}
     *
     * @throws \LogicException When the programs part refuses the program.
     */
    private function input(SampleContext $context, array $details): array
    {
        $program = $details['program'] ?? null;
        $registration = SessionRegistration::from((string) $details['registration']);
        $sent = ['registration'];
        $values = ['registration' => $registration];
        $made = is_string($program) ? $context->programs[$program] : $this->eventProgram($context, $details);
        if (($details['audience'] ?? null) === 'private') {
            $sent[] = 'private';
            $values['private'] = true;
        }
        if (is_string($details['note'] ?? null)) {
            $sent[] = 'note';
            $values['note'] = $details['note'];
        }

        return [$made, new SessionInput(...[...$values, 'sent' => $sent])];
    }

    /**
     * The program of type event a row that names no program is a session of: one by the row's title, made
     * from the row the first time it is met (its text, category, who it is for, prices and seats).
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  The row.
     *
     * @throws \LogicException When the programs part refuses it.
     */
    private function eventProgram(SampleContext $context, array $details): ProgramDetails
    {
        $title = (string) $details['title'];
        $key = 'event:'.$title;
        if (isset($context->programs[$key])) {
            return $context->programs[$key];
        }
        $audience = (string) ($details['audience'] ?? 'everyone');
        $levels = SampleSetWords::EVENT_LEVELS[(string) array_search($details, SampleSetWords::SESSIONS, true)] ?? null;
        $made = $this->programs->create(new NewProgram(
            name: $title,
            description: is_string($details['description'] ?? null) ? $details['description'] : '',
            pricingLevels: $levels === null && ! is_int($details['member'] ?? null)
                ? [PricingLevelInput::blank()]
                : ProgramSamples::levelsOf($levels ?? [[null, null, (int) $details['member'], is_int($details['nonmember'] ?? null) ? $details['nonmember'] : null, null, null]], $this->money(0)->currency),
            lengthSeconds: null,
            seats: is_int($details['seats'] ?? null) ? $details['seats'] : null,
            ageLines: [],
            type: ProgramType::EventProgram,
            audience: $audience === 'private' || $audience === 'members' ? ProgramAudience::Members : ProgramAudience::Everyone,
            categoryIds: [$context->categories[(string) $details['category']]->id],
            agreementsAsked: ! isset($details['online']),
        ));
        if ($made instanceof Refusal) {
            throw new \LogicException("The sample program {$title} was refused: {$made->devMessage}");
        }

        return $context->programs[$key] = $this->programs->find($made->public_id) ?? throw new \LogicException('A program made is on record.');
    }

    /**
     * Where a row's sessions are: an area, online, or a place elsewhere.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  The row.
     */
    private function place(SampleContext $context, array $details): SessionPlaceInput
    {
        return match (true) {
            isset($details['online']) => new SessionPlaceInput(SessionPlaceType::Online, onlineLink: (string) $details['online']),
            isset($details['elsewhere']) => new SessionPlaceInput(SessionPlaceType::Elsewhere, words: (string) $details['elsewhere']),
            default => new SessionPlaceInput(SessionPlaceType::Area),
        };
    }

    /**
     * The key of the area a row's sessions are placed in on the calendar: its first part's, else its one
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
     * The areas a session of a row books (EVT-25): its parts, each an area held from so many minutes after
     * the session starts until so many, where the row names them, else its one area for the whole session;
     * none for a row online or elsewhere.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, mixed>  $details  The row.
     * @param  \DateTimeImmutable  $start  The session's start.
     * @return list<BookedAreaInput>
     */
    private static function areasOf(SampleContext $context, array $details, \DateTimeImmutable $start): array
    {
        if (isset($details['online']) || isset($details['elsewhere'])) {
            return [];
        }
        $parts = $details['parts'] ?? null;
        if (! is_array($parts)) {
            return [new BookedAreaInput($context->areas[(string) $details['area']]->id)];
        }

        return array_values(array_map(static fn (array $part): BookedAreaInput => new BookedAreaInput(
            $context->areas[(string) $part[0]]->id,
            $start->modify('+'.(int) $part[1].' minutes'),
            $start->modify('+'.(int) $part[2].' minutes'),
        ), $parts));
    }

    /**
     * The moment a session is made and published: two weeks before it starts, no earlier than the walk
     * and no later than the real now.
     *
     * @param  SampleContext  $context  The load.
     * @param  PlannedSession  $session  The session.
     */
    private function publishedAt(SampleContext $context, PlannedSession $session): \DateTimeImmutable
    {
        $at = $session->start()->modify(self::PUBLISHED_AHEAD);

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
     * The start and end of a session of a row that starts at a moment.
     *
     * @param  \DateTimeImmutable  $start  Its start, where the organization is.
     * @param  array<string, mixed>  $details  The row.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private static function span(\DateTimeImmutable $start, array $details): array
    {
        $minutes = is_int($details['minutes'] ?? null) ? $details['minutes'] : 120;

        return [$start, $start->modify("+{$minutes} minutes")];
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
     * What the events part made; stops the load for a refusal, naming the session.
     *
     * @template TMade of Session|list<Session>
     *
     * @param  TMade|Refusal  $made  The answer.
     * @param  string  $title  The session's title.
     * @return TMade
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function made(Session|array|Refusal $made, string $title): Session|array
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
