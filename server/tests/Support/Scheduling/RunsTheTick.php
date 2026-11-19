<?php

declare(strict_types=1);

namespace Tests\Support\Scheduling;

use App\Contracts\ActorContext;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobEvents;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

/**
 * Runs one built-in job as the built-in schedule runs it (docs/design.md OPS-12, AUD-1): with nobody
 * acting, the clock is moved to the next moment the job is due and the scheduler's own tick,
 * `schedule:run`, runs whatever is due then. The job is found in the schedule by its key, so a test that
 * uses this states what it needs and runs nothing by hand. For a test case that has `runCommand()`.
 */
trait RunsTheTick
{
    /**
     * Run the tick at the job's next moment with nobody acting, and say how the job's own run went.
     *
     * @param  string  $key  The built-in job's key, as `mh cron list` shows it.
     * @return array{ran: bool, failure: ?\Throwable, leftActing: bool} Whether it ran, what it threw, and whether somebody acted after it.
     */
    protected function tickWithNobodyActing(string $key): array
    {
        $rows = $this->app->make(ScheduledJobEvents::class);
        $job = null;
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($rows->rowOf($event) === null && BuiltInSchedule::keyOf($event) === $key) {
                $job = $event;
            }
        }
        $this->assertNotNull($job, "The schedule holds the job {$key}.");
        $actors = $this->app->make(ActorContext::class);
        $actors->forget();
        $outcome = ['ran' => false, 'failure' => null, 'leftActing' => false];
        Event::listen(ScheduledTaskStarting::class, static function (ScheduledTaskStarting $starting) use ($key, &$outcome): void {
            if (BuiltInSchedule::keyOf($starting->task) === $key) {
                $outcome['ran'] = true;
            }
        });
        Event::listen(ScheduledTaskFinished::class, static function (ScheduledTaskFinished $finished) use ($key, $actors, &$outcome): void {
            if (BuiltInSchedule::keyOf($finished->task) === $key) {
                $outcome['leftActing'] = $actors->current() !== null;
            }
        });
        Event::listen(ScheduledTaskFailed::class, static function (ScheduledTaskFailed $failed) use ($key, &$outcome): void {
            if (BuiltInSchedule::keyOf($failed->task) === $key) {
                $outcome['failure'] = $failed->exception;
            }
        });

        $this->travelTo(CarbonImmutable::instance($job->nextRunDate(CarbonImmutable::now()))->utc());
        [$ticked, $output] = $this->runCommand('schedule:run');
        $this->assertSame(0, $ticked, $output);

        return $outcome;
    }
}
