<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\EventGround\TimedClasses;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventMeeting;
use App\Models\TimeEntries\EventTimeEntry;

/**
 * When the sample instructor really started and stopped the one timed class of the set (docs/design.md
 * INS-2, POR-12): the past class whose attendance the attendance chapter took, which the first sample member
 * who signs in teaches ({@see AttendanceSamples}, {@see InstructorSamples}), and whose course the pay
 * arrangements chapter pays by the hours taught ({@see PayArrangementSamples}). No other class is timed, so
 * no other has times. At each meeting they pressed Start class a few minutes after its scheduled start, and
 * the stop is the scheduled end and a few minutes, as a submission made then would have recorded it. The
 * presses were made at those past moments, so they are written as they would have been made, and not
 * through the part's presses, which take only the moment now. Once the teacher has an entry nothing more is
 * written, so a second load adds nothing.
 */
final readonly class TimeEntrySamples implements SampleChapter
{
    /** The roster number of the sample member who teaches it. */
    private const int TEACHER = 0;

    /** How many days back the class that ended is looked for. */
    private const int DAYS_BACK = 28;

    /** How many minutes after the scheduled start Start class was pressed. */
    private const int STARTED_LATE = 4;

    /** How many minutes after the scheduled end the class ended. */
    private const int STOPPED_LATE = 7;

    /**
     * @param  TimedClasses  $timed  Which classes are timed.
     */
    public function __construct(private TimedClasses $timed) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'timeEntries';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'when an instructor started and stopped the timed class';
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
     * Nothing is done through the walk.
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
     * Write the teacher's times at the latest timed class of theirs that ended in the past weeks with its
     * attendance submitted, where they have none yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null || (new EventTimeEntry)->newQuery()->where('person_id', $teacher->id)->exists()) {
            return 0;
        }
        $since = $context->now->modify('-'.self::DAYS_BACK.' days');
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        $classes = (new Event)->newQuery()->whereIn('id', $taught)->whereNull('canceled_at')->whereNotNull('attendance_submitted_at')->orderBy('id')->get()->all();
        $timed = $this->timed->timedOf(array_values($classes));
        $found = null;
        foreach ($classes as $class) {
            if (! in_array($class->id, $timed, true)) {
                continue;
            }
            $meetings = (new EventMeeting)->newQuery()->where('event_id', $class->id)->orderBy('starts_at')->orderBy('id')->get()->all();
            $last = $meetings === [] ? null : $meetings[count($meetings) - 1];
            if ($last !== null && $last->ends_at->toDateTimeImmutable() <= $context->now && $last->ends_at->toDateTimeImmutable() >= $since) {
                $found = $meetings;
            }
        }
        $made = 0;
        foreach ($found ?? [] as $meeting) {
            (new EventTimeEntry([
                'meeting_id' => $meeting->id,
                'person_id' => $teacher->id,
                'started_at' => $meeting->starts_at->addMinutes(self::STARTED_LATE),
                'stopped_at' => $meeting->ends_at->addMinutes(self::STOPPED_LATE),
            ]))->save();
            $made++;
        }

        return $made;
    }
}
