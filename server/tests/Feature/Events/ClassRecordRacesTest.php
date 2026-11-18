<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Events\ConcurrentClassRecords;

/**
 * A class given a meeting to come while the scheduled job of its record waits on its lock (docs/design.md
 * EVT-1): the job, in a process of its own, finds the class over and waits for the row the test holds, as
 * a change of its meetings holds it; the test adds a later meeting and commits. The job reads the meetings
 * again once it holds the lock, finds the class not over, and leaves it unrecorded, so it goes on
 * following its course.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ClassRecordRacesTest extends EventsTestCase
{
    /** How long the test waits for the job to wait on the class's lock, in seconds. */
    private const float MOST_WAIT_SECONDS = 60.0;

    public function test_a_class_given_a_meeting_to_come_while_the_job_waits_is_not_recorded(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $class = $this->events->event('Given another meeting', [$this->ground->category()], self::elsewhere(), $this->at(-3), ['courseId' => $course->id], publish: false);
        $later = CarbonImmutable::instance($this->at(5));

        DB::beginTransaction();
        try {
            $this->stored(Event::class)->whereKey($class->id)->lockForUpdate()->sole();
            $process = proc_open([PHP_BINARY, '-r', ConcurrentClassRecords::command()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $this->assertSame("ready\n", fgets($pipes[1]), 'The job did not get ready.');
            $waited = $this->waitsOnALock();
            (new EventMeeting(['event_id' => $class->id, 'starts_at' => $later, 'ends_at' => $later->addHours(2)]))->save();
            DB::commit();
        } catch (\Throwable $thrown) {
            DB::rollBack();

            throw $thrown;
        }
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), "The job failed: {$answer} {$errors}");
        $this->assertSame('', $errors);
        $this->assertTrue($waited, 'The job waited for the class.');
        $this->assertNull($this->fresh($class)->recorded_at, 'A class with a meeting to come is not recorded.');
    }

    /**
     * Whether another session of the run's database comes to wait on a lock while the test holds the
     * class's row, asked again until it does or the time runs out.
     */
    private function waitsOnALock(): bool
    {
        $until = hrtime(true) + (int) (self::MOST_WAIT_SECONDS * 1e9);
        while (hrtime(true) < $until) {
            $waiting = DB::selectOne('SELECT count(*) AS waiting FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE NOT l.granted AND a.datname = current_database() AND l.pid <> pg_backend_pid()');
            if ((int) ($waiting->waiting ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }
}
