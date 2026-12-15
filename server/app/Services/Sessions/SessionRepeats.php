<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\RecurrenceFrequency;
use App\Enums\Sessions\SessionState;
use App\Models\Sessions\Session;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Sessions\BookedArea;
use App\Support\Sessions\Recurrence;
use App\Support\Sessions\RecurrenceRule;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionDetails;
use App\Support\Sessions\SessionPlace;
use App\Support\Sessions\SessionSettings;
use App\Support\Sessions\SessionTimes;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Repeating a session by a recurrence, the calendar standard's rule, as one act (docs/design.md EVT-15): one
 * session for each date the rule gives after the session's start, through its end, at most 366, each an
 * session of its own in the state of the one repeated, each naming the first session of its run, its start, its
 * end and each area's part moved by whole days on the organization's calendar and kept at its time of day there, across a
 * change of the clocks. No seconds are added. The rule's dates are {@see RecurrenceRule}'s to give.
 *
 * The rule is kept on the run's first session, as the standard's text from the start of the session
 * repeated. A session in no run becomes the first of its run. The last session of a run that is not canceled
 * may be repeated: its repeats join that run, and the run's rule is replaced by the new one, while the
 * sessions already made keep their dates. A session of a run with a later session that is not canceled is not
 * repeated: a run is changed from its end, as the usual calendars change a series. The run's first session,
 * where the rule is written, is locked first, then the session repeated, then the area; the session's times,
 * place and cancel are read again under those locks, so a repeat that waited on a move follows the times
 * moved, and one that waited on a cancel is refused.
 *
 * Every repeat holds the session's areas, and one clash, with another session or among the repeats,
 * makes none of them, unless the caller says to save the double booking anyway. Each repeat is taught by
 * those who teach the event, of a class those still on its program's list of instructors, so a published
 * class repeats only while one of them is left: a class is never published with nobody teaching it (EVT-18).
 * A repeat's picture, pricing levels and tax classes are its program's, as every session's are (EVT-38,
 * EVT-43, PAY-67), so a repeat copies none of them. Each repeat lists
 * the links the session it copies lists (EVT-11), so a run's links stay within it.
 *
 * A recurrence that never ends keeps its sessions made a number of days ahead of today where the
 * organization is, a setting ({@see SessionSettings::RECURRENCE_DAYS_AHEAD}): a repeat makes those within
 * it, and each day {@see makeAhead()} makes the next, each a copy of the run's last session that is not
 * canceled, as a repeat makes them, and none where a repeat would be refused. Such a run is not repeated
 * again: a cancel of this and following sessions ends its rule first. {@see makeAhead()} locks the run's first
 * session and then the area alone, and reads the session it copies under the first session's lock, which every
 * write of a session of a run takes before the session's own.
 */
final readonly class SessionRepeats
{
    /** The most sessions one repeat makes, a year of days. */
    public const int MOST_EVENTS = RecurrenceRule::MOST_EVENTS;

    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /** What a person reads where a run that never ends is repeated again. */
    private const string NEVER_ENDS = 'This run repeats with no end. Cancel this and following events to end it first.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the repeats are made in. Its default connection is asked at each call.
     * @param  SessionRepository  $repository  The sessions.
     * @param  SessionDays  $days  The organization's calendar.
     * @param  AreaRepository  $areas  Whether the area is retired.
     * @param  ProgramRepository  $programs  Whether the program is retired.
     * @param  SessionInstructors  $instructors  Who teaches the session, named on each repeat.
     * @param  SessionLinks  $links  The links the session lists, carried to each repeat.
     * @param  SettingsReader  $settings  How many days ahead a recurrence that never ends keeps its sessions made.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionRepository $repository,
        private SessionDays $days,
        private AreaRepository $areas,
        private ProgramRepository $programs,
        private SessionInstructors $instructors,
        private SessionLinks $links,
        private SettingsReader $settings,
    ) {}

    /**
     * Repeat a session by a recurrence, in the parts the request gives.
     *
     * @param  Session  $session  The session repeated.
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them, from 1 to 99.
     * @param  list<string>  $byDay  The weekdays of a weekly repeat, which left empty is the session's; or the one numbered weekday of a monthly one; empty for none.
     * @param  list<int>  $byMonthDay  The one day of the month of a monthly repeat; empty for none.
     * @param  ?int  $count  How many sessions it holds, the session repeated among them; null where it ends on a day or never.
     * @param  ?string  $until  The day it ends, `Y-m-d` where the organization is; null where it ends by a count or never.
     * @param  bool  $allowDoubleBooking  Whether repeats at a time the area is held are made all the same.
     * @return list<Session>|Refusal The events made, in order; a refusal: `sessionCanceled`; `sessionIncomplete`
     *                               naming `instructors` for a published session whose repeats nobody would teach;
     *                               `unknownReference` for an area, a category or a program retired since;
     *                               `invalidArgument` naming the field of `recurrence` a rule the organization does
     *                               not offer from the session's start fails, more than 366 events among them,
     *                               or `recurrence` for an event of a run with a later session that is not
     *                               canceled or of a run whose rule never ends; `areaClash` naming
     *                               `recurrence`, unless a double booking is
     *                               allowed; `unavailable` where the event's picture cannot be read or kept
     *                               again now.
     */
    public function repeat(Session $session, RecurrenceFrequency $frequency, int $interval, array $byDay, array $byMonthDay, ?int $count, ?string $until, bool $allowDoubleBooking = false): array|Refusal
    {
        if ($session->canceled_at !== null) {
            return SessionRepository::canceled();
        }
        $details = $this->repository->getDetails($session);
        $retired = $this->retired($details, $this->repository->timesOf($session));
        if ($retired !== null) {
            return $retired;
        }
        $through = $this->aheadThrough();
        // Asked here so that a rule refused copies no picture; worked out again under the locks below.
        $planned = $this->planned($this->repository->timesOf($session), $frequency, $interval, $byDay, $byMonthDay, $count, $until, $through);
        if ($planned instanceof Refusal) {
            return $planned;
        }
        $firstOfRun = $session->first_of_run_session_id ?? $session->id;
        $published = $session->state() === SessionState::Published;
        $access = $this->repository->accessOf([$session])[$session->id];

        return $this->connections->connection()->transaction(function () use ($session, $details, $frequency, $interval, $byDay, $byMonthDay, $count, $until, $through, $firstOfRun, $published, $access, $allowDoubleBooking): array|Refusal {
            // Read under the locks, so a change to who teaches it lands before or after the repeats,
            // and a second repeat of it waits and then finds this one's sessions after it.
            // The run's first session before the session repeated, the order every write that takes two sessions
            // of one run takes them in.
            $first = Session::query()->whereKey($firstOfRun)->lockForUpdate()->firstOrFail();
            $locked = $firstOfRun === $session->id ? $first : Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            // A cancel this repeat waited on, of the session alone or of a range of its run, has ended it.
            if ($locked->canceled_at !== null) {
                return SessionRepository::canceled();
            }
            if ($first->recurrence !== null && self::neverEnds(RecurrenceRule::fromText($first->recurrence))) {
                return StandardRefusals::invalidArgument(['recurrence' => self::NEVER_ENDS]);
            }
            // The session's times and place as they stand under the locks: a move that this repeat waited on
            // has moved them since they were first read.
            $planned = $this->planned($this->repository->timesOf($locked), $frequency, $interval, $byDay, $byMonthDay, $count, $until, $through);
            if ($planned instanceof Refusal) {
                return $planned;
            }
            [$rule, $repeats] = $planned;
            $place = SessionRepository::storedPlace($locked);
            if ($this->hasLaterInRun($firstOfRun, $locked->id, $locked->starts_at)) {
                return StandardRefusals::invalidArgument(['recurrence' => 'This event has later events in its run. Repeat the last of them.']);
            }
            $made = $this->made($locked, $firstOfRun, $details, $place, $repeats, $published, $access, $allowDoubleBooking);
            if ($made instanceof Refusal) {
                return $made;
            }
            // The run's rule, from the start of the session repeated, in place of any it had.
            $first->recurrence = $rule;
            $first->save();

            return $made;
        });
    }

    /**
     * The last day a recurrence that never ends keeps its sessions made through: today where the organization
     * is, and the setting's days after it.
     *
     * @return string The day, `Y-m-d` where the organization is.
     */
    public function aheadThrough(): string
    {
        $today = new \DateTimeImmutable($this->days->dayOf($this->days->now()), new \DateTimeZone('UTC'));

        return $today->add(new \DateInterval('P'.$this->settings->integer(SessionSettings::RECURRENCE_DAYS_AHEAD).'D'))->format('Y-m-d');
    }

    /**
     * The runs whose rule never ends and whose next session is due by a day, by the row key of each one's first
     * session, in two statements however many runs there are: one reads the rules that never end, and one, for
     * those runs together, each one's latest session by its start, canceled ones among them, and its
     * last session that is not canceled. A run with no date due ({@see dueAfter()}) needs nothing, whatever its
     * sessions, and costs nothing more. A run with a date due and no session left that is not canceled is among
     * them, since a repeat of it would be refused, and that is told. A kept rule that cannot
     * be read is among them too, so the failure is its run's alone.
     *
     * @param  string  $through  The last day made, `Y-m-d` where the organization is, as {@see aheadThrough()} gives it.
     * @return array<int, string> The public id of each run's first session, by its row key, in key order.
     */
    public function runsDue(string $through): array
    {
        $rules = [];
        $ids = [];
        $due = [];
        foreach ($this->connections->connection()->table('sessions')->whereNotNull('recurrence')->where('recurrence', 'not like', '%COUNT=%')->where('recurrence', 'not like', '%UNTIL=%')->orderBy('id')->get(['id', 'public_id', 'recurrence']) as $row) {
            $key = (int) $row->id;
            $ids[$key] = (string) $row->public_id;
            try {
                $rules[$key] = RecurrenceRule::fromText((string) $row->recurrence);
            } catch (\LogicException) {
                // Made again by makeAhead(), which throws for its run alone.
                $due[$key] = $ids[$key];
            }
        }
        if ($rules === []) {
            ksort($due);

            return $due;
        }
        $runs = $this->runsAsTheyStand(array_keys($rules));
        foreach ($rules as $key => $recurrence) {
            if (RecurrenceRule::daysBetween($recurrence, $this->dueAfter($recurrence, $runs[$key] ?? null), $through, 1) !== []) {
                $due[$key] = $ids[$key];
            }
        }
        ksort($due);

        return $due;
    }

    /**
     * Make the next sessions of a run whose rule never ends, through a day, in a transaction of its own: the
     * days its rule gives after the day {@see dueAfter()} gives, through the day, at most {@see MOST_EVENTS};
     * each a copy of the run's last session that is not canceled, its times moved by whole days, as a repeat
     * makes them, never a double booking. The run's first session is locked and its rule and its sessions read
     * again, so a rule a cancel has ended since, or replaced with one that ends, needs nothing; the session
     * copied is read under that lock alone, and then the area is locked. The copied session's picture is read
     * before the transaction, as a repeat reads it, and again under the lock only where another session is
     * copied by then. One refusal makes none.
     *
     * @param  int  $firstOfRun  The row key of the run's first session.
     * @param  string  $through  The last day made, `Y-m-d` where the organization is.
     * @return array{0: ?string, 1: list<Session>|Refusal} The day not made, `Y-m-d` there: the date that clashed
     *                                                     for a clash, else the first date due; null where none
     *                                                     was due or all were made; and the events made, in
     *                                                     order, or the refusal a repeat would give:
     *                                                     `sessionCanceled` for a run with no event left that is
     *                                                     not canceled; `sessionIncomplete` for a published
     *                                                     class nobody would teach;
     *                                                     `unknownReference` for an area, a category or a program
     *                                                     retired; `areaClash`; `unavailable` where the event's
     *                                                     picture cannot be read or kept now.
     *
     * @throws \LogicException For a kept rule that cannot be read.
     */
    public function makeAhead(int $firstOfRun, string $through): array
    {
        $day = null;

        return $this->connections->connection()->transaction(function () use ($firstOfRun, $through, &$day): array {
            $first = Session::query()->whereKey($firstOfRun)->lockForUpdate()->firstOrFail();
            $recurrence = $first->recurrence === null ? null : RecurrenceRule::fromText($first->recurrence);
            if ($recurrence === null || ! self::neverEnds($recurrence)) {
                return [null, []];
            }
            $run = $this->runsAsTheyStand([$firstOfRun])[$firstOfRun] ?? null;
            $dates = RecurrenceRule::daysBetween($recurrence, $this->dueAfter($recurrence, $run), $through, self::MOST_EVENTS);
            if ($dates === []) {
                return [null, []];
            }
            $day = $dates[0];
            if ($run === null || $run['live'] === null) {
                return [$day, new Refusal(RefusalCode::SessionCanceled, 'Every event of this run is canceled. Cancel this and following events to end it.', 'Every event of the run is canceled.')];
            }
            $source = $run['live'] === $first->id ? $first : Session::query()->whereKey($run['live'])->firstOrFail();
            $times = $this->repository->timesOf($source);
            $details = $this->repository->getDetails($source);
            $place = SessionRepository::storedPlace($source);
            $retired = $this->retired($details, $times);
            if ($retired !== null) {
                return [$day, $retired];
            }
            $repeats = $this->spans($times, self::shifts($this->days->local($source->starts_at), $dates));
            $published = $source->state() === SessionState::Published;
            $access = $this->repository->accessOf([$source])[$source->id];
            $made = $this->made($source, $firstOfRun, $details, $place, $repeats, $published, $access, false);
            if ($made instanceof Refusal && $made->code === RefusalCode::AreaClash) {
                $day = $dates[$this->firstClashing($repeats)] ?? $day;
            }

            return [$made instanceof Refusal ? $day : null, $made];
        });
    }

    /**
     * The day after which a run's dates are due. The job never skips a date nobody moved, and may make a date a
     * second time rather than skip one.
     *
     * It is the run's latest session's day, canceled sessions among them, and never before yesterday, so no date
     * already gone is made. Where the latest session was moved earlier off its date, it still stands for that
     * date: the rule's date nearest its day is later than its day, and the rule's date before that one is held
     * by another session of the run, which is on or after it. Then the count is from that nearest date, so the
     * date is not made again. A latest session moved earlier by more than half the interval cannot be told from
     * one moved later from the date before, so the count is from its own day, and the date it was moved off is
     * made again, to be canceled by hand. A latest session moved later stands for no date after its own day: a
     * date it was moved past, as a weekly session moved nine days on past the next week's date, is not made. A
     * run with no session counts from the rule's start.
     *
     * @param  Recurrence  $recurrence  The run's rule.
     * @param  ?array{latest: \DateTimeImmutable, beforeLatest: ?\DateTimeImmutable, live: ?int}  $run  The run as it stands; null for one with no session.
     * @return string The day, `Y-m-d` where the organization is.
     */
    private function dueAfter(Recurrence $recurrence, ?array $run): string
    {
        $latest = $run === null ? $recurrence->start->format('Y-m-d') : $this->days->dayOf($run['latest']);
        $yesterday = new \DateTimeImmutable($this->days->dayOf($this->days->now()), new \DateTimeZone('UTC'))->sub(new \DateInterval('P1D'))->format('Y-m-d');
        $after = $latest;
        $nearest = RecurrenceRule::nearestDay($recurrence, $latest);
        $before = $run === null || $run['beforeLatest'] === null ? null : $this->days->dayOf($run['beforeLatest']);
        if ($nearest !== null && $nearest > $latest && $before !== null) {
            $held = RecurrenceRule::dayBefore($recurrence, $nearest);
            if ($held !== null && $before >= $held) {
                $after = $nearest;
            }
        }

        return max($after, $yesterday);
    }

    /**
     * Of some repeats refused for a clash in their areas, the first that clashes on its own; the first where
     * none does alone, as where two of them clash with each other.
     *
     * @param  list<SessionTimes>  $repeats  Each repeat's times, with their areas, locked already.
     * @return int The repeat's index.
     */
    private function firstClashing(array $repeats): int
    {
        foreach ($repeats as $index => $times) {
            if ($this->repository->areaClashes(SessionTimes::wantedByArea([$times]), [], 'recurrence') !== null) {
                return $index;
            }
        }

        return 0;
    }

    /**
     * Make the repeats of a session, in the open transaction, under the run's locks: each taught by those who
     * teach the session and given its links. Nothing is written where one is refused.
     *
     * @param  Session  $source  The session copied, read under the locks.
     * @param  int  $firstOfRun  The row key of the run's first session.
     * @param  SessionDetails  $details  The session's facts.
     * @param  ?SessionPlace  $place  The session's place.
     * @param  list<SessionTimes>  $repeats  Each repeat's times, with their areas.
     * @param  bool  $published  Whether the session is published, and so is each repeat.
     * @param  SessionAccess  $access  What the session's registrations open.
     * @param  bool  $allowDoubleBooking  Whether repeats at a time the area is held are made all the same.
     * @return list<Session>|Refusal The events made, in order; a refusal: `sessionIncomplete` naming `instructors`
     *                               for a published session whose repeats nobody would teach; `areaClash` naming
     *                               `recurrence`, unless a double booking is allowed.
     */
    private function made(Session $source, int $firstOfRun, SessionDetails $details, ?SessionPlace $place, array $repeats, bool $published, SessionAccess $access, bool $allowDoubleBooking): array|Refusal
    {
        $teachers = $this->instructors->carriedToRepeats($source);
        if ($published && $teachers === [] && ($this->programs->getByKeys([$source->program_id])[$source->program_id] ?? throw new \LogicException('A session names a program that is on record.'))->isClass()) {
            return new Refusal(RefusalCode::SessionIncomplete, 'You can\'t repeat this class until it has an instructor.', 'The class is published and nobody would teach its repeats.', [SessionRepository::INSTRUCTORS => SessionRepository::NEEDS_INSTRUCTOR]);
        }
        $clash = $this->repository->areaClashes(SessionTimes::wantedByArea($repeats), [], 'recurrence');
        if ($clash !== null && ! $allowDoubleBooking) {
            return $clash;
        }
        $made = [];
        foreach ($repeats as $times) {
            // Registration closes as long before each repeat as it closes before the session repeated, since
            // the close is a number of hours before the start, and each repeat's registrations open what the
            // session's open (R412).
            $made[] = $this->repository->make($details, $place, $times, $firstOfRun, $published, $access);
        }
        $this->instructors->nameOnNew($made, $teachers);
        $this->links->carryToRepeats($source, $made);

        return $made;
    }

    /**
     * The refusal of a session that names a category, a program or an area retired since; null for none.
     *
     * @param  SessionDetails  $details  The session's facts.
     * @param  SessionTimes  $times  Its times, with the areas it books.
     */
    private function retired(SessionDetails $details, SessionTimes $times): ?Refusal
    {
        if (($this->programs->getByKeys([$details->programKey])[$details->programKey] ?? null)?->retired !== false) {
            return SessionRepository::unknown('programId', 'The session\'s program is deleted.');
        }
        $keys = array_values(array_unique(array_map(static fn (BookedArea $area): int => $area->areaKey, $times->areas)));
        foreach ($this->areas->getByKeys($keys) as $area) {
            if ($area->retired) {
                return SessionRepository::unknown('areas', 'An area the event is held in is retired: give it another area first.');
            }
        }

        return null;
    }

    /**
     * Some runs as they stand, in one statement: each one's latest session by its start, canceled ones among
     * them, the session before it, and its last session that is not canceled.
     *
     * @param  list<int>  $runs  The row keys of the runs' first sessions.
     * @return array<int, array{latest: \DateTimeImmutable, beforeLatest: ?\DateTimeImmutable, live: ?int}> By the first session's row key: when the latest session starts, when the one before it starts, null for none, and the row key of the last session that is not canceled, null for none.
     */
    private function runsAsTheyStand(array $runs): array
    {
        $connection = $this->connections->connection();
        $starts = $connection->table('sessions')
            ->where(static function (QueryBuilder $run) use ($runs): void {
                $run->whereIn('sessions.id', $runs)->orWhereIn('sessions.first_of_run_session_id', $runs);
            })
            ->selectRaw('coalesce(sessions.first_of_run_session_id, sessions.id) as run, sessions.id, sessions.canceled_at is null as live, sessions.starts_at as starts');
        $found = [];
        foreach ($connection->table($starts, 'run_sessions')->groupBy('run')->selectRaw('run, max(starts) as latest, (array_agg(starts order by starts desc, id desc))[2] as before_latest, (array_agg(id order by starts desc, id desc) filter (where live))[1] as live_id')->get() as $row) {
            $found[(int) $row->run] = [
                'latest' => new \DateTimeImmutable((string) $row->latest),
                'beforeLatest' => $row->before_latest === null ? null : new \DateTimeImmutable((string) $row->before_latest),
                'live' => $row->live_id === null ? null : (int) $row->live_id,
            ];
        }

        return $found;
    }

    /**
     * Whether a recurrence never ends: it has neither a count nor an end day.
     *
     * @param  Recurrence  $recurrence  The recurrence.
     */
    private static function neverEnds(Recurrence $recurrence): bool
    {
        return $recurrence->count === null && $recurrence->until === null;
    }

    /**
     * The rule and each repeat's times, from the session's.
     *
     * @param  SessionTimes  $times  The session's times, with the areas it books.
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  Every so many of them.
     * @param  list<string>  $byDay  The weekdays, which left empty for a weekly repeat is the session's.
     * @param  list<int>  $byMonthDay  The day of the month.
     * @param  ?int  $count  How many sessions it holds.
     * @param  ?string  $until  The day it ends.
     * @param  string  $through  The last day made of a recurrence that never ends, `Y-m-d` where the organization is.
     * @return array{0: string, 1: list<SessionTimes>}|Refusal The rule's text and each repeat's times; a refusal with code `invalidArgument` as {@see RecurrenceRule::days()} gives it.
     */
    private function planned(SessionTimes $times, RecurrenceFrequency $frequency, int $interval, array $byDay, array $byMonthDay, ?int $count, ?string $until, string $through): array|Refusal
    {
        $start = $this->days->local($times->span->start);
        if ($frequency === RecurrenceFrequency::Weekly && $byDay === []) {
            $byDay = [RecurrenceRule::WEEKDAYS[(int) $start->format('N') - 1]];
        }
        $recurrence = new Recurrence($frequency, $interval, $byDay, $byMonthDay, $count, $until, $start);
        $days = RecurrenceRule::days($recurrence, $through);
        if ($days instanceof Refusal) {
            return $days;
        }

        return [RecurrenceRule::text($recurrence), $this->spans($times, self::shifts($start, $days))];
    }

    /**
     * Each repeat's times: the session's moved by whole days on the organization's calendar, its areas copied
     * with their parts moved alike.
     *
     * @param  SessionTimes  $times  The session's times, with the areas it books.
     * @param  list<int>  $shifts  How many days each repeat lies after the session.
     * @return list<SessionTimes>
     */
    private function spans(SessionTimes $times, array $shifts): array
    {
        $repeats = [];
        foreach ($shifts as $index => $shift) {
            $move = fn (\DateTimeInterface $moment): \DateTimeImmutable => $this->days->movedByDays($moment, $shift);
            $repeats[] = $times->moved($move, $index + 1);
        }

        return $repeats;
    }

    /**
     * Whether a run has a session that is not canceled after one of its sessions: one that starts after that
     * session starts.
     *
     * @param  int  $firstOfRun  The row key of the run's first session.
     * @param  int  $sessionKey  The row key of the session.
     * @param  \DateTimeInterface  $firstStart  When the session starts.
     */
    private function hasLaterInRun(int $firstOfRun, int $sessionKey, \DateTimeInterface $firstStart): bool
    {
        return $this->connections->connection()->table('sessions')
            ->where(static function (QueryBuilder $run) use ($firstOfRun): void {
                $run->where('sessions.id', $firstOfRun)->orWhere('sessions.first_of_run_session_id', $firstOfRun);
            })
            ->where('sessions.id', '<>', $sessionKey)
            ->whereNull('sessions.canceled_at')
            ->where('sessions.starts_at', '>', \DateTimeImmutable::createFromInterface($firstStart)->format(self::MOMENT))
            ->exists();
    }

    /**
     * How many days each date lies after the session's start, on the organization's calendar.
     *
     * @param  \DateTimeImmutable  $start  The session's start, as the organization's clock shows it.
     * @param  list<string>  $days  The dates, `Y-m-d` there.
     * @return list<int>
     */
    private static function shifts(\DateTimeImmutable $start, array $days): array
    {
        $from = new \DateTimeImmutable($start->format('Y-m-d'), new \DateTimeZone('UTC'));

        return array_map(static fn (string $day): int => (int) $from->diff(new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->days, $days);
    }
}
