<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Events\TimedClasses;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Events\EarlyStarts;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * When each instructor really started and stopped each meeting of a class (docs/design.md INS-1, INS-2,
 * POR-12): the one writer of {@see EventTimeEntry} rows. Only a class that is timed, paid by the hours
 * really taught ({@see TimedClasses}), has its times taken. Start class records the server's own moment,
 * never one a caller sends, once: a repeat changes nothing. Submitting the class's attendance records its
 * moment as the stop of each instructor who started the meeting being taught and has none
 * ({@see self::ending()}); End class records
 * one instructor's stop where attendance cannot be submitted yet, as at a meeting before the last.
 * Start class is taken from the organization's minutes before the meeting starts, or earlier where the
 * instructor confirms it ({@see EarlyStarts}); End class, and the stops submitting records, from the start
 * of the meeting's day where the organization is. Either is taken until the class's attendance is
 * submitted, and not more than {@see self::HOURS_AFTER_START} hours after the meeting's
 * scheduled start (EVT-11's bound). A correction sets both times as they should stand, with a reason, at
 * any time. A row is made at the first press or correction, and never before; who taught a meeting and its
 * scheduled times are not stored.
 *
 * Each act holds the class's lock, as submitting its attendance does, so a press and a submission never
 * cross, and the same press sent twice at once records one moment.
 */
final readonly class TimeEntries
{
    /** The most hours after a meeting's scheduled start that a time is taken. */
    public const int HOURS_AFTER_START = 12;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each act runs in. Its default connection is asked at each call.
     * @param  EventDays  $days  The moment now, and the day a meeting falls on where the organization is.
     * @param  EventInstructors  $instructors  Who teaches the class, for a correction.
     * @param  TimedClasses  $timed  Whether the class is timed.
     * @param  EarlyStarts  $early  How early Start class is taken.
     * @param  KeyColumns  $keyColumns  Writes who corrected an entry, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventDays $days,
        private EventInstructors $instructors,
        private TimedClasses $timed,
        private EarlyStarts $early,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Start class: record now as when the person started the meeting, where no start is recorded and the
     * meeting is not ended already. Otherwise the entry is answered as it stands.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor, who presses for themselves.
     * @param  bool  $allowEarly  Whether a start earlier than the organization's minutes before the meeting is taken.
     * @return EventTimeEntry|Refusal A refusal: `notTeachingTime` for a class that is not timed, or saying
     *                                whether it is too early or the time has passed; `tooEarly`;
     *                                `eventCanceled`; `attendanceSubmitted`.
     */
    public function start(EventMeeting $meeting, Person $person, bool $allowEarly = false): EventTimeEntry|Refusal
    {
        return $this->press($meeting, $person, true, $allowEarly);
    }

    /**
     * End class: record now as when the person stopped the meeting, where no stop is recorded. With no
     * start the start stays not recorded, and the scheduled start stands. A stop already recorded, by a
     * press or by the submitting of attendance, is left as it is. The card offers it only where attendance
     * cannot be submitted yet, as at a meeting before the last; submitting fills only a stop still empty.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor, who presses for themselves.
     * @return EventTimeEntry|Refusal The refusals of {@see self::start()} but `tooEarly`, the day not come
     *                                in its place.
     */
    public function end(EventMeeting $meeting, Person $person): EventTimeEntry|Refusal
    {
        return $this->press($meeting, $person, false, false);
    }

    /**
     * Submitting the attendance of a class ends it: for a class that is timed, record the moment as the
     * stop of each instructor who has a start and no stop, at each meeting whose times can still be taken
     * at that moment and no later meeting of which has started: the meeting being taught. At any other
     * meeting nothing is recorded and the scheduled end stands, as at a morning meeting left without End
     * class once the afternoon's has started. Runs inside
     * the submission's transaction, the class's row locked by it.
     *
     * @param  Event  $event  The class, locked.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    public function ending(Event $event, \DateTimeImmutable $at): void
    {
        if (! $this->timed->isTimed($event)) {
            return;
        }
        $now = CarbonImmutable::instance($at);
        $meetings = EventMeeting::query()->where('event_id', $event->id)->orderBy('starts_at')->orderBy('id')->get()->all();
        $lastStarted = null;
        foreach ($meetings as $meeting) {
            if ($meeting->starts_at <= $now) {
                $lastStarted = $meeting->starts_at;
            }
        }
        $open = [];
        foreach ($meetings as $meeting) {
            // A meeting with a later one already started is not the one being taught: its scheduled end stands.
            if ($lastStarted !== null && $meeting->starts_at < $lastStarted) {
                continue;
            }
            if ($this->timeTakenAt($meeting, $now) === null) {
                $open[] = $meeting->id;
            }
        }
        if ($open === []) {
            return;
        }
        $entries = EventTimeEntry::query()->whereIn('meeting_id', $open)->whereNotNull('started_at')->whereNull('stopped_at')
            // To the microsecond, so a start in the same second as the submitting is still before it.
            ->where('started_at', '<', $now->format('Y-m-d H:i:s.uP'))->orderBy('id')->lockForUpdate()->get()->all();
        foreach ($entries as $entry) {
            $entry->stopped_at = $now;
            $entry->save();
        }
    }

    /**
     * Correct a person's times at a meeting: both as they should stand, either null for not recorded, with
     * the reason, when and who, at any time, attendance submitted or not. The audit trail keeps the times
     * before and after and the reason.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor whose times they are.
     * @param  ?\DateTimeImmutable  $startedAt  When they started; null for not recorded.
     * @param  ?\DateTimeImmutable  $stoppedAt  When they stopped, after the start where both are given; null for not recorded.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who corrects them: a person, or an integration key.
     * @return EventTimeEntry|Refusal A refusal: `notFound` for a class that is not timed, and for a person
     *                                who does not teach the class and has no entry at the meeting;
     *                                `eventCanceled`; `invalidArgument` for a stop that is not after its start.
     */
    public function correct(EventMeeting $meeting, Person $person, ?\DateTimeImmutable $startedAt, ?\DateTimeImmutable $stoppedAt, string $reason, ActedBy $by): EventTimeEntry|Refusal
    {
        if ($startedAt !== null && $stoppedAt !== null && $stoppedAt <= $startedAt) {
            return StandardRefusals::invalidArgument(['stoppedAt' => 'The end must be after the start.']);
        }

        return $this->connections->connection()->transaction(function () use ($meeting, $person, $startedAt, $stoppedAt, $reason, $by): EventTimeEntry|Refusal {
            $event = Event::query()->whereKey($meeting->event_id)->lockForUpdate()->firstOrFail();
            if (! $this->timed->isTimed($event)) {
                return StandardRefusals::notFound();
            }
            $entry = $this->entryOf($meeting, $person);
            $teaches = in_array($person->id, array_map(static fn (Person $one): int => $one->id, $this->instructors->of([$event])[$event->id] ?? []), true);
            if ($entry === null && ! $teaches) {
                return StandardRefusals::notFound();
            }
            if ($event->canceled_at !== null) {
                return EventRepository::canceled();
            }
            $entry ??= new EventTimeEntry(['meeting_id' => $meeting->id, 'person_id' => $person->id]);
            $entry->started_at = $startedAt === null ? null : CarbonImmutable::instance($startedAt);
            $entry->stopped_at = $stoppedAt === null ? null : CarbonImmutable::instance($stoppedAt);
            $entry->correction_reason = $reason;
            $entry->corrected_at = CarbonImmutable::instance($this->days->now());
            $entry->fill($this->keyColumns->columns($by, 'event_time_entries', 'corrected'));
            $entry->save();

            return $entry;
        });
    }

    /**
     * The entry of a person at a meeting; null where none is recorded.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The person.
     */
    public function find(EventMeeting $meeting, Person $person): ?EventTimeEntry
    {
        return EventTimeEntry::query()->where('meeting_id', $meeting->id)->where('person_id', $person->id)->first();
    }

    /**
     * Record a press, under the class's lock.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor.
     * @param  bool  $start  Start class where true, End class where false.
     * @param  bool  $allowEarly  For Start class, whether an early one is taken.
     * @return EventTimeEntry|Refusal The entry as it stands after the press, or a refusal of {@see self::start()}.
     */
    private function press(EventMeeting $meeting, Person $person, bool $start, bool $allowEarly): EventTimeEntry|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($meeting, $person, $start, $allowEarly): EventTimeEntry|Refusal {
            $event = Event::query()->whereKey($meeting->event_id)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::instance($this->days->now());
            $refused = $this->refusalAt($event, $meeting, $now, $start ? 'start' : 'end', $allowEarly);
            if ($refused instanceof Refusal) {
                return $refused;
            }
            $entry = $this->entryOf($meeting, $person) ?? new EventTimeEntry(['meeting_id' => $meeting->id, 'person_id' => $person->id]);
            if ($start) {
                // A start pressed once the meeting is ended would come after its end, so it changes nothing.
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
     * @param  Event  $event  The class, locked.
     * @param  EventMeeting  $meeting  The meeting.
     * @param  CarbonImmutable  $now  The moment now.
     * @param  string  $verb  What the press does, `start` or `end`, as the refusal says it.
     * @param  bool  $allowEarly  For Start class, whether an early one is taken.
     */
    private function refusalAt(Event $event, EventMeeting $meeting, CarbonImmutable $now, string $verb, bool $allowEarly): ?Refusal
    {
        if (! $this->timed->isTimed($event)) {
            return new Refusal(RefusalCode::NotTeachingTime, 'This class isn\'t timed, so there is nothing to '.$verb.'.', 'The class is not paid by the hours taught, so no time is taken.');
        }
        if ($event->canceled_at !== null) {
            return EventRepository::canceled();
        }
        if ($event->attendance_submitted_at !== null) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance is already submitted, so the class can\'t be '.($verb === 'start' ? 'started' : 'ended').'. An admin who manages money can correct the times.', 'The event\'s attendance is submitted.');
        }

        if ($verb === 'start') {
            return $this->early->startRefusal($meeting, $allowEarly) ?? $this->tooLate($meeting, $now, $verb);
        }

        return $this->timeTakenAt($meeting, $now, $verb);
    }

    /**
     * Why a time of a meeting is not taken at a moment, before the start of its day where the organization
     * is or more than {@see self::HOURS_AFTER_START} hours after its scheduled start; null where it is.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  CarbonImmutable  $now  The moment.
     * @param  string  $verb  What is refused, `start` or `end`, as the refusal says it.
     */
    private function timeTakenAt(EventMeeting $meeting, CarbonImmutable $now, string $verb = 'start'): ?Refusal
    {
        if ($now < CarbonImmutable::instance($this->days->startOf($this->days->dayOf($meeting->starts_at)))) {
            return new Refusal(RefusalCode::NotTeachingTime, 'You can\'t '.$verb.' a class before the day it is on. This class is on '.$this->days->local($meeting->starts_at)->format('l, F j').'.', 'The meeting\'s day has not begun where the organization is.');
        }

        return $this->tooLate($meeting, $now, $verb);
    }

    /**
     * Why a time of a meeting is not taken at a moment more than {@see self::HOURS_AFTER_START} hours after
     * its scheduled start; null where it is.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  CarbonImmutable  $now  The moment.
     * @param  string  $verb  What is refused, `start` or `end`, as the refusal says it.
     */
    private function tooLate(EventMeeting $meeting, CarbonImmutable $now, string $verb): ?Refusal
    {
        if ($now > $meeting->starts_at->addHours(self::HOURS_AFTER_START)) {
            return new Refusal(RefusalCode::NotTeachingTime, 'You can\'t '.$verb.' a class more than '.self::HOURS_AFTER_START.' hours after its start time. An admin who manages money can correct the times.', 'More than '.self::HOURS_AFTER_START.' hours have passed since the meeting\'s scheduled start.');
        }

        return null;
    }

    /**
     * The entry of a person at a meeting, locked; null where none is recorded.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The person.
     */
    private function entryOf(EventMeeting $meeting, Person $person): ?EventTimeEntry
    {
        return EventTimeEntry::query()->where('meeting_id', $meeting->id)->where('person_id', $person->id)->lockForUpdate()->first();
    }
}
