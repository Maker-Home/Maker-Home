<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\TimeEntries\EventTimeEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentAttendanceSubmission;
use Tests\Support\TestClock;
use Tests\Support\TimeEntries\ConcurrentTimeEntryPress;

/**
 * Start class and End class sent together with another act (docs/design.md INS-2, POR-12): each in a
 * process of its own, released together from a gate, so they truly meet. The class's lock that each press
 * and each submission takes makes Start class pressed twice at once record one start, both answered with
 * it; and End class beside the submitting of the attendance is either taken first, its stop kept by the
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
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->startedAnHourAgo($event);
        $gate = 'test.gate:timeEntryStart-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentTimeEntryPress::command('start', $meeting->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
            ConcurrentTimeEntryPress::command('start', $meeting->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
        ]));

        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $this->assertNotNull($entry->started_at);
        $this->assertSame([$entry->started_at->getTimestamp().' -', $entry->started_at->getTimestamp().' -'], $responses, 'Both are answered the one start recorded.');
    }

    public function test_end_class_beside_the_submitting_is_taken_first_or_refused_and_one_stop_stands(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->startedAnHourAgo($event);
        $this->start($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $gate = 'test.gate:timeEntryEnd-'.bin2hex(random_bytes(4));

        [$ended, $submitted] = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentTimeEntryPress::command('end', $meeting->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
            ConcurrentAttendanceSubmission::command($event->public_id, $teacher->public_id, $this->money(0)->currency, $gate),
        ]));

        $this->assertSame('submitted', $submitted);
        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $submittedAt = $this->stored(Event::class)->whereKey($event->id)->sole()->attendance_submitted_at;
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
     * Move a class's one meeting by hand to have started an hour before the test's clock, which the
     * processes run on from, and to end an hour after it.
     *
     * @param  Event  $event  The class.
     * @return EventMeeting The meeting, as stored after.
     */
    private function startedAnHourAgo(Event $event): EventMeeting
    {
        $meeting = $this->meetings($event)[0];
        $now = CarbonImmutable::now();
        DB::transaction(function () use ($meeting, $now): void {
            $stored = $this->stored(EventMeeting::class)->whereKey($meeting->id)->lockForUpdate()->firstOrFail();
            $stored->forceFill(['starts_at' => $now->subHour(), 'ends_at' => $now->addHour()]);
            $stored->save();
        });

        return $this->meetings($event)[0];
    }
}
