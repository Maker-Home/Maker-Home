<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * When each instructor really started and stopped each meeting of a class (docs/design.md INS-1, INS-2,
 * POR-12): the one writer of {@see EventTimeEntry} rows. Start class and End class record the server's own
 * moment, never one a caller sends, once each: a repeat changes nothing. A press is taken from the start of
 * the meeting's day where the organization is, until the class's attendance is submitted, and not more
 * than {@see self::HOURS_AFTER_START} hours after the meeting's scheduled start (EVT-11's bound). A
 * correction sets both times as they should stand, with a reason, at any time. A row is made at the first
 * press or correction, and never before; who taught a meeting and its scheduled times are not stored.
 *
 * Each act holds the class's lock, as submitting its attendance does, so a press and a submission never
 * cross, and the same press sent twice at once records one moment.
 */
final readonly class TimeEntries
{
    /** The most hours after a meeting's scheduled start that a press is taken. */
    public const int HOURS_AFTER_START = 12;

    /**
     * @param  ConnectionInterface  $database  The transaction each act runs in.
     * @param  EventDays  $days  The moment now, and the day a meeting falls on where the organization is.
     * @param  EventInstructors  $instructors  Who teaches the class, for a correction.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventDays $days,
        private EventInstructors $instructors,
    ) {}

    /**
     * Start class: record now as when the person started the meeting, where no start is recorded and the
     * meeting is not ended already. Otherwise the entry is answered as it stands.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor, who presses for themselves.
     * @return EventTimeEntry|Refusal A refusal: `eventCanceled`; `attendanceSubmitted`; `notTeachingTime`
     *                                saying whether the day has not come or the time has passed.
     */
    public function start(EventMeeting $meeting, Person $person): EventTimeEntry|Refusal
    {
        return $this->press($meeting, $person, true);
    }

    /**
     * End class: record now as when the person stopped the meeting, where no stop is recorded. With no
     * start pressed the start stays not recorded, and the scheduled start stands. Otherwise the entry is
     * answered as it stands.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  The instructor, who presses for themselves.
     * @return EventTimeEntry|Refusal The refusals of {@see self::start()}.
     */
    public function end(EventMeeting $meeting, Person $person): EventTimeEntry|Refusal
    {
        return $this->press($meeting, $person, false);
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
     * @param  Person  $by  Who corrects them.
     * @return EventTimeEntry|Refusal A refusal: `notFound` for a person who does not teach the class and has
     *                                no entry at the meeting; `eventCanceled`; `malformed` for a stop that is
     *                                not after its start.
     */
    public function correct(EventMeeting $meeting, Person $person, ?\DateTimeImmutable $startedAt, ?\DateTimeImmutable $stoppedAt, string $reason, Person $by): EventTimeEntry|Refusal
    {
        if ($startedAt !== null && $stoppedAt !== null && $stoppedAt <= $startedAt) {
            return StandardRefusals::malformed(['stoppedAt' => 'The end must be after the start.']);
        }

        return $this->database->transaction(function () use ($meeting, $person, $startedAt, $stoppedAt, $reason, $by): EventTimeEntry|Refusal {
            $event = Event::query()->whereKey($meeting->event_id)->lockForUpdate()->firstOrFail();
            $entry = $this->entryOf($meeting, $person);
            $teaches = in_array($person->id, array_map(static fn (Person $one): int => $one->id, $this->instructors->of([$event])[$event->id] ?? []), true);
            if ($entry === null && ! $teaches) {
                return StandardRefusals::notFound();
            }
            if ($event->canceled_at !== null) {
                return EventBook::canceled();
            }
            $entry ??= new EventTimeEntry(['meeting_id' => $meeting->id, 'person_id' => $person->id]);
            $entry->started_at = $startedAt === null ? null : CarbonImmutable::instance($startedAt);
            $entry->stopped_at = $stoppedAt === null ? null : CarbonImmutable::instance($stoppedAt);
            $entry->correction_reason = $reason;
            $entry->corrected_at = CarbonImmutable::instance($this->days->now());
            $entry->corrected_by_person_id = $by->id;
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
     * @return EventTimeEntry|Refusal The entry as it stands after the press, or a refusal of {@see self::start()}.
     */
    private function press(EventMeeting $meeting, Person $person, bool $start): EventTimeEntry|Refusal
    {
        return $this->database->transaction(function () use ($meeting, $person, $start): EventTimeEntry|Refusal {
            $event = Event::query()->whereKey($meeting->event_id)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::instance($this->days->now());
            $refused = $this->refusalAt($event, $meeting, $now);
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
     */
    private function refusalAt(Event $event, EventMeeting $meeting, CarbonImmutable $now): ?Refusal
    {
        if ($event->canceled_at !== null) {
            return EventBook::canceled();
        }
        if ($event->attendance_submitted_at !== null) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance is already submitted, so the class can\'t be started or ended. An admin who manages money can correct the times.', 'The event\'s attendance is submitted.');
        }
        if ($now < CarbonImmutable::instance($this->days->startOf($this->days->dayOf($meeting->starts_at)))) {
            return new Refusal(RefusalCode::NotTeachingTime, 'You can\'t start a class before the day it is on. This class is on '.$this->days->local($meeting->starts_at)->format('l, F j').'.', 'The meeting\'s day has not begun where the organization is.');
        }
        if ($now > $meeting->starts_at->addHours(self::HOURS_AFTER_START)) {
            return new Refusal(RefusalCode::NotTeachingTime, 'You can\'t start or end a class more than '.self::HOURS_AFTER_START.' hours after its start time. An admin who manages money can correct the times.', 'More than '.self::HOURS_AFTER_START.' hours have passed since the meeting\'s scheduled start.');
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
