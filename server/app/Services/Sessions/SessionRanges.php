<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Sessions\RegisteredPeople;
use App\Contracts\Sessions\SessionAttendance;
use App\Enums\Sessions\SessionRange;
use App\Http\Resources\Sessions\SessionRangeCount;
use App\Http\Resources\Sessions\SessionRangeCounts;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Sessions\RecurrenceRule;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionLinkInput;
use App\Support\Sessions\SessionRangeRefused;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionSettings;
use App\Support\Sessions\SessionTimes;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A cancel, a move, a change of facts or a setting of instructors or links of several sessions of a run as
 * one act (EVT-15, EVT-8, EVT-1, EVT-11), each session changed by the rules of one session: this session,
 * this and following sessions, or all sessions, the usual calendars' three choices.
 *
 * The run is the sessions that name its first session, and that session; a session that keeps a recurrence
 * is a run though no other session is made yet, as one that never ends may be, so a cancel of this and
 * following sessions can end its rule. This and following sessions are the session named and every session
 * of its run that starts after it; all sessions are every session of the run; from either, a session that
 * has started, is canceled or holds attendance is left as it is, the session named included, and a range of
 * more than {@see MOST_EVENTS} sessions is refused. Each session is canceled, moved or set by the rules of
 * one session ({@see SessionRepository}, {@see SessionInstructors}, {@see SessionLinks}), so each announces
 * its own hook, and what follows from it, every registration canceled and refunded or each person told and
 * keeping the seat, is that hook's, carried out after the commit by the worker: nothing here moves money or
 * sends a notice. The range is one change, the first refusal of any of its sessions undoing every session
 * changed before it and being the answer. Locks are taken in one order: the run's first session and then
 * the session named, which the version check of the call locks before the code runs
 * ({@see SessionRecordResource}), the order every write that takes two sessions of one run takes them in;
 * then, in one statement, the other sessions of the range, lower key first, and any session a repeat added
 * to the run while that statement waited, whose keys are higher; then, for a move, the area. A range named
 * from a session it leaves as it is changes nothing and is refused, since a move is measured from the
 * session named. A cancel past the session named ends the run's recurrence ({@see RecurrenceRule::endingOn()}),
 * written only where that is earlier than the end the rule has; a move that moves the sessions to other days
 * starts the rule again from the sessions the choice moved ({@see RecurrenceRule::movedTo()}), as the usual
 * calendars make them a series of their own, and a move to days its patterns cannot say is refused whole.
 */
final readonly class SessionRanges
{
    /**
     * The most sessions one range changes: a run kept made ahead holds at most 366 sessions that have not started,
     * since the days ahead it is kept made are 366 at most ({@see SessionSettings::MOST_RECURRENCE_DAYS_AHEAD}).
     */
    public const int MOST_EVENTS = 400;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the range is changed in. Its default connection is asked at each call.
     * @param  SessionRepository  $repository  Each session's own cancel and move, and the check of the area.
     * @param  SessionDays  $days  The time now, and a moment's day where the organization is.
     * @param  SessionAttendance  $attendance  Which sessions hold attendance, so they are left as they are.
     * @param  RegisteredPeople  $people  How many people hold a registration on the sessions of each range.
     * @param  SessionInstructors  $instructors  Who teaches each session of a range.
     * @param  SessionLinks  $links  The links each session of a range lists.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionRepository $repository,
        private SessionDays $days,
        private SessionAttendance $attendance,
        private RegisteredPeople $people,
        private SessionInstructors $instructors,
        private SessionLinks $links,
    ) {}

    /**
     * Cancel a session, or a range of its run, with one reason.
     *
     * @param  Session  $session  The session named; it is given the stored values after the change.
     * @param  SessionRange  $range  Which sessions.
     * @param  string  $reason  Why, as people will read it.
     * @return Session|Refusal A refusal: `sessionEnded` for the session named alone, over; `invalidArgument` naming `range`
     *                         for a session of no run, or a range of more than {@see MOST_EVENTS} sessions.
     */
    public function cancel(Session $session, SessionRange $range, string $reason): Session|Refusal
    {
        if ($range === SessionRange::ThisSession) {
            return $this->repository->cancel($session, $reason);
        }

        try {
            return $this->connections->connection()->transaction(function () use ($session, $range, $reason): Session {
                [$run, $reached] = $this->lockedRange($session, $range);
                foreach ($reached as $one) {
                    $canceled = $this->repository->cancel($one, $reason);
                    if ($canceled instanceof Refusal) {
                        throw new SessionRangeRefused($canceled);
                    }
                }
                $this->endRule($session, $range, $run);

                return $this->asStored($session);
            });
        } catch (SessionRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Change the facts, the times or the place of an event, or of a range of its run, with what was sent: each
     * event of the range is changed by the rules of one event ({@see SessionRepository::change()}), so a
     * published one announces its own `session.changed` with the fields that changed on it, and a class is
     * refused what is set on its program. What its registrations open, where sent, is then given to each session
     * of the range whole ({@see SessionRepository::setAccess()}), written apart from its other facts; sent with
     * no fact, it is set alone, and the facts as they stand are not judged again. Its times and place, where
     * sent, are given last ({@see scheduled()}). A session named that is canceled is refused as its own change is.
     * One refusal changes no session, neither its facts, its access nor its times.
     *
     * @param  Session  $session  The session named; it is given the stored values after the change.
     * @param  SessionRange  $range  Which sessions.
     * @param  SessionInput  $input  What changes.
     * @param  ?\Closure(Person): bool  $reaches  Whether the caller reaches a person, for the words of a
     *                                            refusal; null to name nobody.
     * @param  ?SessionAccess  $access  What the registrations of each session of the range open from now, each
     *                                  place one the caller may see; null to leave it as it is.
     * @param  ?\Closure(SessionAccess, SessionAccess): (SessionAccess|Refusal)  $keep  What each session is given of
     *                                                                                  `$access`, from its own arrangement
     *                                                                                  read under its lock and `$access`, or
     *                                                                                  its refusal; null to give each
     *                                                                                  `$access` as it is.
     * @param  ?SessionSchedule  $schedule  The session named's times, place and reason, each as sent; null, or one that sends none of them, to leave them as they are.
     * @param  bool  $allowDoubleBooking  Whether a session at a time an area it books is held is saved all the same.
     * @return Session|Refusal A refusal as {@see SessionRepository::change()}, {@see SessionRepository::setAccess()} or
     *                         {@see scheduled()} gives one for any session of the range; `invalidArgument` naming `range` for
     *                         a session of no run, or a range of more than {@see MOST_EVENTS} sessions.
     */
    public function change(Session $session, SessionRange $range, SessionInput $input, ?\Closure $reaches = null, ?SessionAccess $access = null, ?\Closure $keep = null, ?SessionSchedule $schedule = null, bool $allowDoubleBooking = false): Session|Refusal
    {
        $moves = $schedule !== null && ! $schedule->isEmpty();
        $change = function (Session $one) use ($input, $reaches, $access, $keep): Session|Refusal {
            if ($access !== null && $input->hasNoDetail()) {
                // The access alone: the facts, as they stand, are not judged again.
                return $this->repository->setAccess($one, $access, $keep);
            }
            $changed = $this->repository->change($one, $input, $reaches);

            return $changed instanceof Refusal || $access === null ? $changed : $this->repository->setAccess($one, $access, $keep);
        };
        $changesFacts = ! $moves || ! $input->hasNoDetail() || $access !== null;

        try {
            // The facts are written before the access and the times, so a later refusal undoes them.
            return $this->connections->connection()->transaction(function () use ($session, $range, $change, $changesFacts, $moves, $schedule, $allowDoubleBooking): Session {
                if ($changesFacts) {
                    $changed = $range === SessionRange::ThisSession ? $change($session) : $this->eachOf($session, $range, $change);
                    if ($changed instanceof Refusal) {
                        throw new SessionRangeRefused($changed);
                    }
                }
                if ($moves) {
                    $moved = $this->scheduled($session, $range, $schedule, $allowDoubleBooking);
                    if ($moved instanceof Refusal) {
                        throw new SessionRangeRefused($moved);
                    }
                }

                return $this->asStored($session);
            });
        } catch (SessionRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Move an event, or a range of its run: give it the times and place sent, as {@see scheduled()} gives them, and
     * nothing else.
     *
     * @param  Session  $session  The session named; it is given the stored values after the move.
     * @param  SessionRange  $range  Which sessions.
     * @param  SessionSchedule  $schedule  The session named's times, place and reason, each as sent.
     * @param  bool  $allowDoubleBooking  Whether a session at a time an area it books is held is saved all the same.
     * @return Session|Refusal A refusal as {@see scheduled()} gives one.
     */
    public function move(Session $session, SessionRange $range, SessionSchedule $schedule, bool $allowDoubleBooking): Session|Refusal
    {
        $moved = $this->scheduled($session, $range, $schedule, $allowDoubleBooking);

        return $moved instanceof Refusal ? $moved : $this->asStored($session);
    }

    /**
     * Give a session, or a range of its run, the times and place sent for the session named. Each other session
     * of the range gets the same change moved by its own distance in days from the session named, on the
     * organization's calendar: a start, an end and each area's part sent are moved alike, and what is not sent
     * stays as each session has it. Every session of the range is checked against the areas it would book at once,
     * the range's own sessions not counted, so a clash among them is found too.
     *
     * @param  Session  $session  The session named.
     * @param  SessionRange  $range  Which sessions.
     * @param  SessionSchedule  $schedule  The session named's times, place and reason, each as sent.
     * @param  bool  $allowDoubleBooking  Whether a session at a time an area it books is held is saved all the same.
     * @return Session|Refusal A refusal as {@see SessionRepository::schedule()} gives one for any session of the range;
     *                         for a session named that the range leaves as it is, the refusal its own move
     *                         gives (`sessionCanceled`, `sessionEnded`, `attendanceTaken`), or else
     *                         `invalidArgument` naming `range`; `invalidArgument` naming `range` for a session of no run,
     *                         or a range of more than {@see MOST_EVENTS} sessions; `invalidArgument` naming `startsAt`
     *                         for a move the run's repeat cannot be said on.
     */
    private function scheduled(Session $session, SessionRange $range, SessionSchedule $schedule, bool $allowDoubleBooking): Session|Refusal
    {
        if ($range === SessionRange::ThisSession) {
            return $this->repository->schedule($session, $schedule, $allowDoubleBooking);
        }

        try {
            return $this->connections->connection()->transaction(function () use ($session, $range, $schedule, $allowDoubleBooking): Session {
                [$run, $reached] = $this->lockedRange($session, $range);
                if (! in_array($session->id, array_map(static fn (Session $one): int => $one->id, $reached), true)) {
                    // Left as it is, the session named would keep its old times, from which the others are moved.
                    $alone = $this->repository->wouldSchedule($session, $schedule);
                    throw new SessionRangeRefused($alone instanceof Refusal ? $alone : self::namedLeft());
                }
                $oldStart = $session->starts_at;
                $rule = $schedule->startsAt === null ? null : $this->movedRule($session, $run, $oldStart->toDateTimeImmutable(), $schedule->startsAt, $reached);
                $plans = [];
                $wanted = [];
                foreach ($reached as $one) {
                    $distance = $this->daysBetween($oldStart, $one->starts_at);
                    $own = $one->id === $session->id ? $schedule : $schedule->moved(fn (\DateTimeImmutable $moment): \DateTimeImmutable => $this->days->movedByDays($moment, $distance));
                    $would = $this->repository->wouldSchedule($one, $own);
                    if ($would instanceof Refusal) {
                        throw new SessionRangeRefused($would);
                    }
                    $plans[] = [$one, $own];
                    $wanted[] = $would[1];
                }
                $clash = $this->repository->areaClashes(SessionTimes::wantedByArea($wanted), array_map(static fn (array $plan): int => $plan[0]->id, $plans), 'areas');
                if ($clash !== null && ! $allowDoubleBooking) {
                    throw new SessionRangeRefused($clash);
                }
                foreach ($plans as [$one, $own]) {
                    // The range's one check of the area answered above: each session's own is the caller's to allow.
                    $moved = $this->repository->schedule($one, $own, true);
                    if ($moved instanceof Refusal) {
                        throw new SessionRangeRefused($moved);
                    }
                }
                if ($rule !== null) {
                    $first = Session::query()->whereKey($session->first_of_run_session_id ?? $session->id)->firstOrFail();
                    $first->recurrence = $rule;
                    $first->save();
                }

                return $this->asStored($session);
            });
        } catch (SessionRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Set who teaches an event, or each event of a range of its run, whole: each event's list is replaced by
     * the people sent, by the rules of one event ({@see SessionInstructors::set()}), so a person named newly on
     * a class who is not on its program's list is refused for any event of the range. A session named that is
     * canceled is refused as its own setting is.
     *
     * @param  Session  $session  The session named; it is given the stored values after the change.
     * @param  SessionRange  $range  Which sessions.
     * @param  list<Person>  $people  Who teaches each from now, each once, eight at most, in the order sent.
     * @return Session|Refusal A refusal as {@see SessionInstructors::set()} gives one for any session of the range;
     *                         `invalidArgument` naming `range` for a session of no run, or a range of more than
     *                         {@see MOST_EVENTS} sessions.
     */
    public function setInstructors(Session $session, SessionRange $range, array $people): Session|Refusal
    {
        $set = fn (Session $one): Session|Refusal => ($refused = $this->instructors->set($one, $people)) instanceof Refusal ? $refused : $one;
        if ($range === SessionRange::ThisSession) {
            return $set($session);
        }

        return $this->eachOf($session, $range, $set);
    }

    /**
     * Set the links of a session, or of each session of a range of its run, whole: each session's list is replaced by
     * the links sent, by the rules of one session ({@see SessionLinks::setBy()}), which asks the permission of each
     * session, so a caller who may not set any one session of the range sets none. A session named that is canceled
     * is refused as its own setting is.
     *
     * @param  Session  $session  The session named; it is given the stored values after the change.
     * @param  SessionRange  $range  Which sessions.
     * @param  list<SessionLinkInput>  $links  The links of each from now, in order, twenty at most.
     * @param  Caller  $caller  Who sets them.
     * @return Session|Refusal A refusal as {@see SessionLinks::setBy()} gives one for any session of the range;
     *                         `invalidArgument` naming `range` for a session of no run, or a range of more than
     *                         {@see MOST_EVENTS} sessions.
     */
    public function setLinks(Session $session, SessionRange $range, array $links, Caller $caller): Session|Refusal
    {
        $set = fn (Session $one): Session|Refusal => ($refused = $this->links->setBy($caller, $one, $links, $one->id === $session->id)) instanceof Refusal ? $refused : $one;
        if ($range === SessionRange::ThisSession) {
            return $set($session);
        }

        return $this->eachOf($session, $range, $set);
    }

    /**
     * Do one session's act to each session of a range, lower key first, in one transaction under the range's
     * locks, the first refusal undoing every session changed before it.
     *
     * @param  Session  $session  The session named.
     * @param  SessionRange  $range  This and following sessions, or all sessions.
     * @param  \Closure(Session): (Session|Refusal)  $act  One session's act.
     * @return Session|Refusal The session named as stored after the change, or the first refusal.
     */
    private function eachOf(Session $session, SessionRange $range, \Closure $act): Session|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($session, $range, $act): Session {
                [, $reached] = $this->lockedRange($session, $range);
                if ($session->canceled_at !== null) {
                    throw new SessionRangeRefused(SessionRepository::canceled());
                }
                foreach ($reached as $one) {
                    $done = $act($one);
                    if ($done instanceof Refusal) {
                        throw new SessionRangeRefused($done);
                    }
                }

                return $this->asStored($session);
            });
        } catch (SessionRangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * What a cancel or a move of each session would change for each of the three choices, told before it is
     * done, read for them all in a number of statements that does not grow with them.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, SessionRangeCounts> By the sessions' row keys.
     */
    public function countsOf(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $firsts = array_values(array_unique(array_map(static fn (Session $session): int => $session->first_of_run_session_id ?? $session->id, $sessions)));
        $runs = $this->runsOf($firsts);
        $ranges = [];
        foreach ($sessions as $session) {
            $first = $session->first_of_run_session_id ?? $session->id;
            $run = $runs[$first] ?? [];
            if (self::isRun($session, $run)) {
                foreach ([SessionRange::ThisAndFollowing, SessionRange::AllSessions] as $range) {
                    $ranges["{$session->id}.{$range->value}"] = $this->reach($session->id, $range, $run);
                }
            }
        }
        $held = $this->attendance->listWithAttendance(array_values(array_unique(array_merge([], ...array_values($ranges)))));
        $sets = [];
        foreach ($sessions as $session) {
            $alone = $session->canceled_at === null && ! $this->repository->isOver($session);
            $sets["{$session->id}.".SessionRange::ThisSession->value] = $alone ? [$session->id] : [];
        }
        foreach ($ranges as $name => $keys) {
            $sets[$name] = array_values(array_diff($keys, $held));
        }
        $people = $this->people->countBySet($sets);
        $counts = [];
        foreach ($sessions as $session) {
            $count = static function (SessionRange $range) use ($session, $sets, $people): ?SessionRangeCount {
                $name = "{$session->id}.{$range->value}";

                return isset($sets[$name]) ? new SessionRangeCount(count($sets[$name]), $people[$name]) : null;
            };
            $counts[$session->id] = new SessionRangeCounts(
                $count(SessionRange::ThisSession) ?? new SessionRangeCount(0, 0),
                $count(SessionRange::ThisAndFollowing),
                $count(SessionRange::AllSessions),
            );
        }

        return $counts;
    }

    /**
     * The sessions of a range, locked, with the run as it stands under the locks, in the open transaction.
     *
     * @param  Session  $session  The session named, locked by the version check of the call.
     * @param  SessionRange  $range  This and following sessions, or all sessions.
     * @return array{0: array<int, array{canceled: bool, start: \DateTimeImmutable}>, 1: list<Session>} The run by its sessions' row keys, and the sessions of the range to change, lower key first.
     *
     * @throws SessionRangeRefused With code `invalidArgument` naming `range` for a session of no run, or a range of
     *                             more than {@see MOST_EVENTS} sessions.
     */
    private function lockedRange(Session $session, SessionRange $range): array
    {
        $first = $session->first_of_run_session_id ?? $session->id;
        $run = $this->runsOf([$first])[$first];
        if (! self::isRun($session, $run)) {
            throw new SessionRangeRefused(StandardRefusals::invalidArgument(['range' => 'This event is not part of a run.']));
        }
        $reach = self::atMost($this->reach($session->id, $range, $run));
        $others = array_values(array_diff(array_unique([...$reach, $first]), [$session->id]));
        /** @var array<int, Session> $locked */
        $locked = $this->lockAll($others);
        // Read again under the locks: a repeat that waited on the run's first session has added its sessions since,
        // each with a key above every one locked, so they are locked after them.
        $run = $this->runsOf([$first])[$first];
        $reach = self::atMost($this->reach($session->id, $range, $run));
        $added = array_values(array_diff($reach, array_keys($locked), [$session->id]));
        $locked += $this->lockAll($added);
        $locked[$session->id] = $session;
        $held = $this->attendance->listWithAttendance($reach);
        $keys = array_values(array_diff($reach, $held));
        sort($keys);

        return [$run, array_map(static fn (int $key): Session => $locked[$key], $keys)];
    }

    /**
     * Whether a session is of a run: its run holds another session, or it keeps a recurrence itself, which one
     * that never ends may keep before any other session is made.
     *
     * @param  Session  $session  The session.
     * @param  array<int, array{canceled: bool, start: \DateTimeImmutable}>  $run  Its run, by its sessions' row keys.
     */
    private static function isRun(Session $session, array $run): bool
    {
        return count($run) > 1 || ($session->first_of_run_session_id === null && $session->recurrence !== null);
    }

    /**
     * The sessions of a range, where they are no more than one range changes.
     *
     * @param  list<int>  $reach  The sessions' row keys.
     * @return list<int> The same keys.
     *
     * @throws SessionRangeRefused With code `invalidArgument` naming `range` for more than {@see MOST_EVENTS} sessions.
     */
    private static function atMost(array $reach): array
    {
        if (count($reach) > self::MOST_EVENTS) {
            throw new SessionRangeRefused(StandardRefusals::invalidArgument(['range' => 'That would change more than '.self::MOST_EVENTS.' events at once. Choose a later event and This and following events.']));
        }

        return $reach;
    }

    /**
     * Some sessions locked for a change, lower key first, in one statement.
     *
     * @param  list<int>  $keys  The sessions' row keys.
     * @return array<int, Session> By their row keys.
     */
    private function lockAll(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return Session::query()->whereKey($keys)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
    }

    /**
     * The sessions of some runs, each with whether it is canceled and when it starts, in one statement.
     *
     * @param  list<int>  $firsts  The row keys of the runs' first sessions.
     * @return array<int, array<int, array{canceled: bool, start: \DateTimeImmutable}>> By the first sessions' keys, then by each session's.
     */
    private function runsOf(array $firsts): array
    {
        $rows = $this->connections->connection()->table('sessions')
            ->where(static function (QueryBuilder $run) use ($firsts): void {
                $run->whereIn('sessions.id', $firsts)->orWhereIn('sessions.first_of_run_session_id', $firsts);
            })
            ->get(['sessions.id', 'sessions.first_of_run_session_id', 'sessions.canceled_at', 'sessions.starts_at'])->all();
        $runs = [];
        foreach ($rows as $row) {
            $key = (int) $row->id;
            $first = $row->first_of_run_session_id === null ? $key : (int) $row->first_of_run_session_id;
            $runs[$first][$key] = [
                'canceled' => $row->canceled_at !== null,
                'start' => new \DateTimeImmutable((string) $row->starts_at),
            ];
        }

        return $runs;
    }

    /**
     * The sessions a range of a run reaches, before attendance is asked: this and following sessions, or all
     * sessions, but those that have started or are canceled.
     *
     * @param  int  $named  The row key of the session named.
     * @param  SessionRange  $range  This and following sessions, or all sessions.
     * @param  array<int, array{canceled: bool, start: \DateTimeImmutable}>  $run  The run, by its sessions' row keys.
     * @return list<int> The sessions' row keys.
     */
    private function reach(int $named, SessionRange $range, array $run): array
    {
        $now = $this->days->now();
        $from = $run[$named]['start'] ?? null;
        $reach = [];
        foreach ($run as $key => $one) {
            $inRange = $range === SessionRange::AllSessions || $key === $named || ($from !== null && $one['start'] > $from);
            if ($inRange && $one['start'] > $now && ! $one['canceled']) {
                $reach[] = $key;
            }
        }

        return $reach;
    }

    /**
     * End the run's recurrence where a cancel past the session named ends it: this and following sessions on
     * the day before the named session, all sessions on the day before the first session of the run that has
     * not started, or on the day of its latest session where none is left; written only where that is earlier
     * than the end the rule has.
     *
     * @param  Session  $session  The session named.
     * @param  SessionRange  $range  This and following sessions, or all sessions.
     * @param  array<int, array{canceled: bool, start: \DateTimeImmutable}>  $run  The run as it stood under the locks.
     */
    private function endRule(Session $session, SessionRange $range, array $run): void
    {
        $first = Session::query()->whereKey($session->first_of_run_session_id ?? $session->id)->firstOrFail();
        if ($first->recurrence === null) {
            return;
        }
        $now = $this->days->now();
        $starts = array_values(array_map(static fn (array $one): \DateTimeImmutable => $one['start'], $run));
        if ($range === SessionRange::ThisAndFollowing) {
            $from = $run[$session->id]['start'] ?? null;
            if ($from === null) {
                return;
            }
            $day = self::dayBefore($this->days->dayOf($from));
        } else {
            $coming = array_values(array_filter($starts, static fn (\DateTimeImmutable $start): bool => $start > $now));
            if ($coming !== []) {
                $day = self::dayBefore($this->days->dayOf(min($coming)));
            } elseif ($starts !== []) {
                $day = $this->days->dayOf(max($starts));
            } else {
                return;
            }
        }
        $recurrence = RecurrenceRule::fromText($first->recurrence);
        $ended = RecurrenceRule::endingOn($recurrence, $day);
        $last = RecurrenceRule::lastDay($recurrence);
        if ($last !== null && $ended->until !== null && $ended->until >= $last) {
            return;
        }
        $first->recurrence = RecurrenceRule::text($ended);
        $first->save();
    }

    /**
     * The run's recurrence started again where a move of the range moves its sessions to other days: the text
     * to keep, worked out before any session is moved, so a move its patterns cannot say changes nothing.
     *
     * As on a calendar, the rule from then on describes the sessions the choice moved: for this and following
     * sessions from the session named, for all sessions from the earliest session the range moves. It is the old
     * rule's pattern moved by the same days, started on that session's day moved, or, where that session was moved
     * by hand off the pattern, on the pattern's day nearest it moved; its count is the sessions of the run from
     * that session on that are not canceled. Where the rule starts after that session, as it does after a move of
     * this and following sessions, it starts again on its own first day moved and counts from that day. A move that changes only the time of day changes no day, and the
     * rule, which holds days, is kept as it is. Each session of the range on a day the old rule gave falls on a
     * day the new rule gives; where one would not, the patterns the organization offers cannot say the run as
     * moved, and the move is refused. A session moved by hand off the old rule is moved as the rest are and
     * stays off the rule, as it was.
     *
     * @param  Session  $session  The session named.
     * @param  array<int, array{canceled: bool, start: \DateTimeImmutable}>  $run  The run as it stood under the locks, before the move.
     * @param  \DateTimeImmutable  $oldStart  The session named's start before the move.
     * @param  \DateTimeImmutable  $newStart  Its start as sent.
     * @param  list<Session>  $reached  The sessions the range moves, the session named among them.
     * @return ?string The rule's text; null where the run keeps no rule or no session moves to another day.
     *
     * @throws SessionRangeRefused With code `invalidArgument` naming `startsAt` where the run as moved cannot be said.
     */
    private function movedRule(Session $session, array $run, \DateTimeImmutable $oldStart, \DateTimeImmutable $newStart, array $reached): ?string
    {
        $days = $this->daysBetween($oldStart, $newStart);
        if ($days === 0) {
            return null;
        }
        $kept = Session::query()->whereKey($session->first_of_run_session_id ?? $session->id)->value('recurrence');
        if (! is_string($kept)) {
            return null;
        }
        $from = $oldStart;
        foreach ($reached as $one) {
            $start = $run[$one->id]['start'] ?? null;
            if ($start !== null && $start < $from) {
                $from = $start;
            }
        }
        $old = RecurrenceRule::fromText($kept);
        // Read through the run's last session, however long a run with no end has stood.
        $starts = array_values(array_map(static fn (array $one): \DateTimeImmutable => $one['start'], $run));
        $lastDay = max($old->start->format('Y-m-d'), $this->days->dayOf($starts === [] ? $from : max($starts)));
        $oldDays = RecurrenceRule::occurrences($old, $lastDay);
        // Where the rule already starts after that session, as after a move of this and following sessions, it
        // starts again on its own first day moved, and counts the sessions from that day on.
        $ruleStart = $this->days->dayOf($from) < $oldDays[0] ? $oldDays[0] : null;
        $following = 0;
        foreach ($run as $one) {
            $at = $one['start'];
            if ($one['canceled']) {
                continue;
            }
            if ($ruleStart === null ? $at >= $from : $this->days->dayOf($at) >= $ruleStart) {
                $following++;
            }
        }
        $slot = self::nearest($oldDays, $this->days->dayOf($from));
        $local = $this->days->local($newStart);
        $start = new \DateTimeImmutable(self::daysOn($slot, $days).' '.$local->format('H:i:s'), $local->getTimezone());
        $moved = RecurrenceRule::movedTo($old, $start, $days, $following);
        if ($moved instanceof Refusal) {
            throw new SessionRangeRefused(self::ruleCannotFollow());
        }
        $onOld = array_flip($oldDays);
        $newDays = array_flip(RecurrenceRule::occurrences($moved, self::daysOn($lastDay, max($days, 0))));
        foreach ($reached as $one) {
            $first = $run[$one->id]['start'] ?? null;
            $day = $first === null ? null : $this->days->dayOf($first);
            if ($day !== null && isset($onOld[$day]) && ! isset($newDays[self::daysOn($day, $days)])) {
                throw new SessionRangeRefused(self::ruleCannotFollow());
            }
        }

        return RecurrenceRule::text($moved);
    }

    /**
     * Of some days, the one nearest a day, the earlier of two as near; the day itself where it is among them.
     *
     * @param  list<string>  $days  The days, `Y-m-d`, at least one.
     * @param  string  $day  The day, `Y-m-d`.
     * @return string The day, `Y-m-d`.
     */
    private static function nearest(array $days, string $day): string
    {
        $utc = new \DateTimeZone('UTC');
        $at = new \DateTimeImmutable($day, $utc);
        $nearest = $days[0];
        foreach ($days as $one) {
            $apart = abs((int) $at->diff(new \DateTimeImmutable($one, $utc))->format('%r%a'));
            if ($apart < abs((int) $at->diff(new \DateTimeImmutable($nearest, $utc))->format('%r%a'))) {
                $nearest = $one;
            }
        }

        return $nearest;
    }

    /**
     * The refusal of a move of a range named from a session the range leaves as it is, where one session's own
     * move would not be refused.
     */
    private static function namedLeft(): Refusal
    {
        return StandardRefusals::invalidArgument(['range' => 'You can\'t move other events from this one: it has started or has people checked in. Move it alone, or choose the next event and This and following events.']);
    }

    /**
     * The refusal of a move of a range to days the run's repeat cannot be said on.
     */
    private static function ruleCannotFollow(): Refusal
    {
        return StandardRefusals::invalidArgument(['startsAt' => 'You can\'t move these events together to that day: their repeat can\'t be kept on it. Choose another day, or move this event alone.']);
    }

    /**
     * How many days lie from one moment's day to another's, on the organization's calendar.
     *
     * @param  \DateTimeInterface  $from  The first moment.
     * @param  \DateTimeInterface  $to  The second; earlier gives a negative count.
     */
    private function daysBetween(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return (int) new \DateTimeImmutable($this->days->dayOf($from), $utc)->diff(new \DateTimeImmutable($this->days->dayOf($to), $utc))->format('%r%a');
    }

    /**
     * A day some days on from another.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on; negative for earlier.
     * @return string The day, `Y-m-d`.
     */
    private static function daysOn(string $day, int $days): string
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * The day before a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return string The day before, `Y-m-d`.
     */
    private static function dayBefore(string $day): string
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d');
    }

    /**
     * The session named as it is stored after the change, given to the session the caller holds.
     *
     * @param  Session  $session  The session named.
     */
    private function asStored(Session $session): Session
    {
        $stored = Session::query()->whereKey($session->id)->firstOrFail();
        $session->setRawAttributes($stored->getAttributes(), true);

        return $session;
    }
}
