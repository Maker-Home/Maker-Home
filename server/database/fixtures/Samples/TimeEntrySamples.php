<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Sessions\TimedSessions;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Models\TimeEntries\TimeEntry;

/**
 * When the sample instructor really started and stopped the one timed session of the set (docs/design.md
 * INS-2, POR-12): the past session whose attendance the attendance chapter took, which the first sample member
 * who signs in teaches ({@see AttendanceSamples}, {@see InstructorSamples}), and whose program the pay
 * arrangements chapter pays by the hours taught ({@see PayArrangementSamples}). No other session is timed, so
 * no other has times. They pressed Start session a few minutes after its scheduled start, and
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

    /** How many minutes after the scheduled start Start session was pressed. */
    private const int STARTED_LATE = 4;

    /** How many minutes after the scheduled end the session ended. */
    private const int STOPPED_LATE = 7;

    /**
     * @param  TimedSessions  $timed  Which classes are timed.
     */
    public function __construct(private TimedSessions $timed) {}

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
        if ($teacher === null || (new TimeEntry)->newQuery()->where('person_id', $teacher->id)->exists()) {
            return 0;
        }
        $since = $context->now->modify('-'.self::DAYS_BACK.' days');
        $taught = (new SessionInstructor)->newQuery()->where('person_id', $teacher->id)->select('session_id');
        $sessions = (new Session)->newQuery()->whereIn('id', $taught)->whereNull('canceled_at')->whereNotNull('attendance_submitted_at')->orderBy('id')->get()->all();
        $timed = $this->timed->listTimed(array_values($sessions));
        $found = null;
        foreach ($sessions as $session) {
            if (! in_array($session->id, $timed, true)) {
                continue;
            }
            if ($session->ends_at->toDateTimeImmutable() <= $context->now && $session->ends_at->toDateTimeImmutable() >= $since) {
                $found = $session;
            }
        }
        $made = 0;
        if ($found !== null) {
            (new TimeEntry([
                'session_id' => $found->id,
                'person_id' => $teacher->id,
                'started_at' => $found->starts_at->addMinutes(self::STARTED_LATE),
                'stopped_at' => $found->ends_at->addMinutes(self::STOPPED_LATE),
            ]))->save();
            $made++;
        }

        return $made;
    }
}
