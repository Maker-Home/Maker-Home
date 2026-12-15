<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Models\Sessions\Session;
use App\Models\TimeEntries\TimeEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentAttendanceSubmission;
use Tests\Support\TestClock;
use Tests\Support\TimeEntries\ConcurrentTimeEntryPress;

/**
 * Start session and End session sent together with another act (docs/design.md INS-2, POR-12): each in a
 * process of its own, released together from a gate, so they truly meet. The session's lock that each press
 * and each submission takes makes Start session pressed twice at once record one start, both answered with
 * it; and End session beside the submitting of the attendance is either taken first, its stop kept by the
 * submission, or refused as submitted, the submission's stop standing, and never both.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TimeEntryRacesTest extends TimeEntriesTestCase
{
    use ReleasesProcessesTogether;

    public function test_start_class_pressed_twice_at_once_records_one_start(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $session = $this->startedAnHourAgo($session);
        $gate = 'test.gate:timeEntryStart-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentTimeEntryPress::command('start', $session->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
            ConcurrentTimeEntryPress::command('start', $session->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
        ]));

        $entry = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $this->assertNotNull($entry->started_at);
        $this->assertSame([$entry->started_at->getTimestamp().' -', $entry->started_at->getTimestamp().' -'], $responses, 'Both are answered the one start recorded.');
    }

    public function test_end_class_beside_the_submitting_is_taken_first_or_refused_and_one_stop_stands(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $session = $this->startedAnHourAgo($session);
        $this->start($session, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $gate = 'test.gate:timeEntryEnd-'.bin2hex(random_bytes(4));

        [$ended, $submitted] = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentTimeEntryPress::command('end', $session->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
            ConcurrentAttendanceSubmission::command($session->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
        ]));

        $this->assertSame('submitted', $submitted);
        $entry = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $submittedAt = $this->stored(Session::class)->whereKey($session->id)->sole()->attendance_submitted_at;
        $this->assertNotNull($entry->started_at);
        $this->assertNotNull($entry->stopped_at);
        $this->assertNotNull($submittedAt);
        if ($ended === 'attendanceSubmitted') {
            $this->assertTrue($entry->stopped_at->equalTo($submittedAt), 'Submitted first, its moment is the stop.');
        } else {
            $this->assertSame($entry->started_at->getTimestamp().' '.$entry->stopped_at->getTimestamp(), $ended);
            $this->assertTrue($entry->stopped_at->lessThan($submittedAt), 'Ended first, the press\'s own moment stands, before the submitting.');
        }
    }

    /**
     * Move a class by hand to have started an hour before the test's clock, which the processes run on
     * from, and to end an hour after it.
     *
     * @param  Session  $session  The class.
     * @return Session The class, as stored after.
     */
    private function startedAnHourAgo(Session $session): Session
    {
        $now = CarbonImmutable::now();
        DB::transaction(function () use ($session, $now): void {
            $stored = $this->stored(Session::class)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $stored->forceFill(['starts_at' => $now->subHour(), 'ends_at' => $now->addHour()]);
            $stored->save();
        });

        return $this->stored(Session::class)->whereKey($session->id)->sole();
    }
}
