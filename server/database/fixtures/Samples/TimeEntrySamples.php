<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventMeeting;
use App\Models\TimeEntries\EventTimeEntry;

/**
 * When the sample instructor really started and stopped two past classes (docs/design.md INS-2, POR-12):
 * the first sample member who signs in teaches the past class whose attendance the attendance chapter took
 * and the last class that ended, which the instructors chapter names them on ({@see AttendanceSamples},
 * {@see InstructorSamples}). At each meeting of the first they pressed Start class a few minutes after its
 * scheduled start and End class a little after its end; at the second they pressed Start class and never End
 * class, so its end is not recorded and the scheduled end stands. The presses were made at those past
 * moments, so they are written as they would have been made, and not through the part's presses, which take
 * only the moment now. Once the teacher has an entry nothing more is written, so a second load adds nothing.
 */
final readonly class TimeEntrySamples implements SampleChapter
{
    /** The roster number of the sample member who teaches them. */
    private const int TEACHER = 0;

    /** How many days back the classes that ended are looked for. */
    private const int DAYS_BACK = 28;

    /** How many minutes after the scheduled start Start class was pressed. */
    private const int STARTED_LATE = 4;

    /** How many minutes after the scheduled end End class was pressed. */
    private const int STOPPED_LATE = 7;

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
        return 'when an instructor started and stopped two past classes';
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
     * Write the teacher's presses at their two latest classes that ended in the past weeks, the one with
     * its attendance submitted whole and the other with End class never pressed, where they have none yet.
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
        $classes = (new Event)->newQuery()->whereIn('id', $taught)->whereNull('canceled_at')->orderBy('id')->get()->all();
        $ended = [];
        foreach ($classes as $class) {
            $meetings = (new EventMeeting)->newQuery()->where('event_id', $class->id)->orderBy('starts_at')->orderBy('id')->get()->all();
            $last = $meetings === [] ? null : $meetings[count($meetings) - 1];
            if ($last !== null && $last->ends_at->toDateTimeImmutable() <= $context->now && $last->ends_at->toDateTimeImmutable() >= $since) {
                $ended[] = [$class, $meetings];
            }
        }
        $submitted = array_values(array_filter($ended, static fn (array $one): bool => $one[0]->attendance_submitted_at !== null));
        $open = array_values(array_filter($ended, static fn (array $one): bool => $one[0]->attendance_submitted_at === null));
        $made = 0;
        foreach ([[array_pop($submitted), true], [array_pop($open), false]] as [$found, $endPressed]) {
            if ($found === null) {
                continue;
            }
            foreach ($found[1] as $meeting) {
                (new EventTimeEntry([
                    'meeting_id' => $meeting->id,
                    'person_id' => $teacher->id,
                    'started_at' => $meeting->starts_at->addMinutes(self::STARTED_LATE),
                    'stopped_at' => $endPressed ? $meeting->ends_at->addMinutes(self::STOPPED_LATE) : null,
                ]))->save();
                $made++;
            }
        }

        return $made;
    }
}
