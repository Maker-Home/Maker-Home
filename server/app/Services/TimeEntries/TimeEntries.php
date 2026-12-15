<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Sessions\TimedSessions;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\TimeEntries\TimeEntry;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Sessions\EarlyStarts;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * When each instructor really started and stopped a class (docs/design.md INS-1, INS-2, POR-12): the one
 * writer of {@see TimeEntry} rows. Only a class that is timed, paid by the hours really taught
 * ({@see TimedSessions}), has its times taken. Start session records the server's own moment, never one a
 * caller sends, once: a repeat changes nothing. Submitting the session's attendance records its moment as the
 * stop of each instructor who started it and has none ({@see self::ending()}); End session records one
 * instructor's stop at any time before that. Start session is taken from the organization's minutes before
 * the session starts, or earlier where the instructor confirms it ({@see EarlyStarts}); End session, and the
 * stops submitting records, from the start of the session's day where the organization is. Either is taken
 * until the session's attendance is submitted, and not more than {@see self::HOURS_AFTER_START} hours after
 * its scheduled start (EVT-11's bound). A correction sets both times as they should stand, with a reason,
 * at any time. A row is made at the first press or correction, and never before; who taught a class and its
 * scheduled times are not stored.
 *
 * Each act holds the session's lock, as submitting its attendance does, so a press and a submission never
 * cross, and the same press sent twice at once records one moment.
 */
final readonly class TimeEntries
{
    /** The most hours after a class's scheduled start that a time is taken. */
    public const int HOURS_AFTER_START = 12;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each act runs in. Its default connection is asked at each call.
     * @param  SessionDays  $days  The moment now, and the day a class falls on where the organization is.
     * @param  SessionInstructors  $instructors  Who teaches the class, for a correction.
     * @param  TimedSessions  $timed  Whether the class is timed.
     * @param  EarlyStarts  $early  How early Start session is taken.
     * @param  KeyColumns  $keyColumns  Writes who corrected an entry, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionDays $days,
        private SessionInstructors $instructors,
        private TimedSessions $timed,
        private EarlyStarts $early,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Start session: record now as when the person started the class, where no start is recorded and the
     * class is not ended already. Otherwise the entry is answered as it stands.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The instructor, who presses for themselves.
     * @param  bool  $allowEarly  Whether a start earlier than the organization's minutes before the class is taken.
     * @return TimeEntry|Refusal A refusal: `notTeachingTime` for a class that is not timed, or saying
     *                           whether it is too early or the time has passed; `tooEarly`;
     *                           `sessionCanceled`; `attendanceSubmitted`.
     */
    public function start(Session $session, Person $person, bool $allowEarly = false): TimeEntry|Refusal
    {
        return $this->press($session, $person, true, $allowEarly);
    }

    /**
     * End session: record now as when the person stopped the class, where no stop is recorded. With no start
     * the start stays not recorded, and the scheduled start stands. A stop already recorded, by a press or by
     * the submitting of attendance, is left as it is; submitting fills only a stop still empty.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The instructor, who presses for themselves.
     * @return TimeEntry|Refusal The refusals of {@see self::start()} but `tooEarly`, the day not come
     *                           in its place.
     */
    public function end(Session $session, Person $person): TimeEntry|Refusal
    {
        return $this->press($session, $person, false, false);
    }

    /**
     * Submitting the attendance of a session ends it: for a class that is timed, record the moment as the
     * stop of each instructor who has a start and no stop, where the session's times can still be taken at
     * that moment; otherwise nothing is recorded and the scheduled end stands. Runs inside the submission's
     * transaction, the session's row locked by it.
     *
     * @param  Session  $session  The class, locked.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    public function ending(Session $session, \DateTimeImmutable $at): void
    {
        if (! $this->timed->isTimed($session)) {
            return;
        }
        $now = CarbonImmutable::instance($at);
        if ($this->timeTakenAt($session, $now) !== null) {
            return;
        }
        $entries = TimeEntry::query()->where('session_id', $session->id)->whereNotNull('started_at')->whereNull('stopped_at')
            // To the microsecond, so a start in the same second as the submitting is still before it.
            ->where('started_at', '<', $now->format('Y-m-d H:i:s.uP'))->orderBy('id')->lockForUpdate()->get()->all();
        foreach ($entries as $entry) {
            $entry->stopped_at = $now;
            $entry->save();
        }
    }

    /**
     * Correct a person's times at a class: both as they should stand, either null for not recorded, with
     * the reason, when and who, at any time, attendance submitted or not. The audit trail keeps the times
     * before and after and the reason.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The instructor whose times they are.
     * @param  ?\DateTimeImmutable  $startedAt  When they started; null for not recorded.
     * @param  ?\DateTimeImmutable  $stoppedAt  When they stopped, after the start where both are given; null for not recorded.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who corrects them: a person, or an integration key.
     * @return TimeEntry|Refusal A refusal: `notFound` for a class that is not timed, and for a person
     *                           who does not teach the class and has no entry at it;
     *                           `sessionCanceled`; `invalidArgument` for a stop that is not after its start.
     */
    public function correct(Session $session, Person $person, ?\DateTimeImmutable $startedAt, ?\DateTimeImmutable $stoppedAt, string $reason, ActedBy $by): TimeEntry|Refusal
    {
        if ($startedAt !== null && $stoppedAt !== null && $stoppedAt <= $startedAt) {
            return StandardRefusals::invalidArgument(['stoppedAt' => 'The end must be after the start.']);
        }

        return $this->connections->connection()->transaction(function () use ($session, $person, $startedAt, $stoppedAt, $reason, $by): TimeEntry|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if (! $this->timed->isTimed($locked)) {
                return StandardRefusals::notFound();
            }
            $entry = $this->entryOf($locked, $person);
            $teaches = in_array($person->id, array_map(static fn (Person $one): int => $one->id, $this->instructors->of([$locked])[$locked->id] ?? []), true);
            if ($entry === null && ! $teaches) {
                return StandardRefusals::notFound();
            }
            if ($locked->canceled_at !== null) {
                return SessionRepository::canceled();
            }
            $entry ??= new TimeEntry(['session_id' => $locked->id, 'person_id' => $person->id]);
            $entry->started_at = $startedAt === null ? null : CarbonImmutable::instance($startedAt);
            $entry->stopped_at = $stoppedAt === null ? null : CarbonImmutable::instance($stoppedAt);
            $entry->correction_reason = $reason;
            $entry->corrected_at = CarbonImmutable::instance($this->days->now());
            $entry->fill($this->keyColumns->columns($by, 'time_entries', 'corrected'));
            $entry->save();

            return $entry;
        });
    }

    /**
     * The entry of a person at a class; null where none is recorded.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The person.
     */
    public function find(Session $session, Person $person): ?TimeEntry
    {
        return TimeEntry::query()->where('session_id', $session->id)->where('person_id', $person->id)->first();
    }

    /**
     * Record a press, under the session's lock.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The instructor.
     * @param  bool  $start  Start session where true, End session where false.
     * @param  bool  $allowEarly  For Start session, whether an early one is taken.
     * @return TimeEntry|Refusal The entry as it stands after the press, or a refusal of {@see self::start()}.
     */
    private function press(Session $session, Person $person, bool $start, bool $allowEarly): TimeEntry|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $person, $start, $allowEarly): TimeEntry|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::instance($this->days->now());
            $refused = $this->refusalAt($locked, $now, $start ? 'start' : 'end', $allowEarly);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            $entry = $this->entryOf($locked, $person) ?? new TimeEntry(['session_id' => $locked->id, 'person_id' => $person->id]);
            if ($start) {
                // A start pressed once the class is ended would come after its end, so it changes nothing.
                if ($entry->started_at !== null || $entry->stopped_at !== null) {
                    return $entry;
                }
                $entry->started_at = $now;
            } else {
                if ($entry->stopped_at !== null || ($entry->started_at !== null && $now <= $entry->started_at)) {
                    return $entry;
                }
                $entry->stopped_at = $now;
            }
            $entry->save();

            return $entry;
        });
    }

    /**
     * Why a press is not taken now; null where it is.
     *
     * @param  Session  $session  The class, locked.
     * @param  CarbonImmutable  $now  The moment now.
     * @param  string  $verb  What the press does, `start` or `end`, as the refusal says it.
     * @param  bool  $allowEarly  For Start session, whether an early one is taken.
     */
    private function refusalAt(Session $session, CarbonImmutable $now, string $verb, bool $allowEarly): ?Refusal
    {
        if (! $this->timed->isTimed($session)) {
            return new Refusal(RefusalCode::NotTeachingTime, 'This class isn\'t timed, so there is nothing to '.$verb.'.', 'The class is not paid by the hours taught, so no time is taken.');
        }
        if ($session->canceled_at !== null) {
            return SessionRepository::canceled();
        }
        if ($session->attendance_submitted_at !== null) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance is already submitted, so the class can\'t be '.($verb === 'start' ? 'started' : 'ended').'. An admin who manages money can correct the times.', 'The event\'s attendance is submitted.');
        }

        if ($verb === 'start') {
            return $this->early->startRefusal($session, $allowEarly) ?? $this->tooLate($session, $now, $verb);
        }

        return $this->timeTakenAt($session, $now, $verb);
    }

    /**
     * Why a time of a class is not taken at a moment, before the start of its day where the organization
     * is or more than {@see self::HOURS_AFTER_START} hours after its scheduled start; null where it is.
     *
     * @param  Session  $session  The class.
     * @param  CarbonImmutable  $now  The moment.
     * @param  string  $verb  What is refused, `start` or `end`, as the refusal says it.
     */
    private function timeTakenAt(Session $session, CarbonImmutable $now, string $verb = 'start'): ?Refusal
    {
        if ($now < CarbonImmutable::instance($this->days->startOf($this->days->dayOf($session->starts_at)))) {
            return new Refusal(RefusalCode::NotTeachingTime, 'You can\'t '.$verb.' a class before the day it is on. This class is on '.$this->days->local($session->starts_at)->format('l, F j').'.', 'The class\'s day has not begun where the organization is.');
        }

        return $this->tooLate($session, $now, $verb);
    }

    /**
     * Why a time of a class is not taken at a moment more than {@see self::HOURS_AFTER_START} hours after
     * its scheduled start; null where it is.
     *
     * @param  Session  $session  The class.
     * @param  CarbonImmutable  $now  The moment.
     * @param  string  $verb  What is refused, `start` or `end`, as the refusal says it.
     */
    private function tooLate(Session $session, CarbonImmutable $now, string $verb): ?Refusal
    {
        if ($now > $session->starts_at->addHours(self::HOURS_AFTER_START)) {
            return new Refusal(RefusalCode::NotTeachingTime, 'You can\'t '.$verb.' a class more than '.self::HOURS_AFTER_START.' hours after its start time. An admin who manages money can correct the times.', 'More than '.self::HOURS_AFTER_START.' hours have passed since the class\'s scheduled start.');
        }

        return null;
    }

    /**
     * The entry of a person at a class, locked; null where none is recorded.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The person.
     */
    private function entryOf(Session $session, Person $person): ?TimeEntry
    {
        return TimeEntry::query()->where('session_id', $session->id)->where('person_id', $person->id)->lockForUpdate()->first();
    }
}
