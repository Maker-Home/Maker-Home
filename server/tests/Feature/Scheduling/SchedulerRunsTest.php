<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Console\Commands\Scheduling\RunBuiltInJobCommand;
use App\Jobs\Scheduling\PurgeSchedulerRuns;
use App\Services\Scheduling\BuiltInJobProcesses;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\SchedulerRuns;
use App\Services\Scheduling\StuckSchedulerRuns;
use App\Support\PublicIdGenerator;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The scheduler's row for every run (docs/design.md OPS-12, D163): written from Laravel's own events as
 * a tick runs each job, failed with the error a job threw, skipped when its run before still holds it,
 * ended by the process that finishes a background run, written in the tick by each built-in job's own
 * process, ended as failed by the watch once a dead process left it running past its limit, and purged
 * after a week.
 *
 * Each test ticks at a moment of its own, a day a year ahead, so the rows it reads are its own.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SchedulerRunsTest extends TestCase
{
    #[Group('slow')]
    public function test_a_tick_writes_a_row_for_each_built_in_daily_job_and_runs_the_purge_in_the_tick(): void
    {
        $midnight = now()->utc()->addYear()->addDays(1)->startOfDay();
        $daily = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->expression === '0 0 * * *') {
                $daily[] = BuiltInSchedule::keyOf($event);
            }
        }
        $this->assertContains('App\Jobs\RateLimits\PurgeSecurityEvents', $daily);
        $this->assertContains(PurgeSchedulerRuns::key(), $daily);
        $this->assertGreaterThanOrEqual(3, count($daily), 'The rate limits part\'s purge, the stored log\'s and this part\'s own.');
        $runs = $this->app->make(SchedulerRuns::class);
        $old = 'testing.old.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $recent = 'testing.recent.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $this->travelTo($midnight->copy()->subDays(SchedulerRuns::KEEP_DAYS)->subMinute());
        $runs->finish($runs->start($old), null);
        $this->travelTo($midnight->copy()->subDay());
        $runs->finish($runs->start($recent), null);

        [$listed, $list] = $this->runCommand('schedule:list');
        $this->travelTo($midnight);
        [$ran, $output] = $this->runCommand('schedule:run');

        $this->assertSame(0, $listed, $list);
        $this->assertSame(0, $ran, $output);
        foreach ($daily as $key) {
            $this->assertStringContainsString($key, $list);
            $row = DB::table('scheduler_runs')->where('job', $key)->where('started_at', $midnight->format('Y-m-d H:i:s.uP'))->first();
            $this->assertNotNull($row, "A run row for {$key}.");
            $this->assertNotNull($row->ended_at);
        }
        $purge = DB::table('scheduler_runs')->where('job', PurgeSchedulerRuns::key())->where('started_at', $midnight->format('Y-m-d H:i:s.uP'))->first();
        $this->assertNotNull($purge);
        $this->assertSame(['succeeded', null, getmypid()], [$purge->state, $purge->error, (int) $purge->process_id]);
        $this->assertSame(0, DB::table('scheduler_runs')->where('job', $old)->count(), 'The purge ran in the tick.');
        $this->assertSame(1, DB::table('scheduler_runs')->where('job', $recent)->count());
    }

    public function test_a_job_that_throws_is_recorded_failed_with_its_error(): void
    {
        $key = 'testing.throws.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $this->app->make(Schedule::class)->call(static function (): void {
            throw new \RuntimeException('The job broke.');
        })->name($key)->everyMinute();
        $this->travelTo(now()->utc()->addYear()->addDays(2)->setTime(3, 7));

        $this->runCommand('schedule:run');

        $row = DB::table('scheduler_runs')->where('job', $key)->first();
        $this->assertNotNull($row);
        $this->assertSame(['failed', 'The job broke.'], [$row->state, $row->error]);
        $this->assertNotNull($row->ended_at);
    }

    public function test_a_job_still_running_when_its_time_comes_again_is_skipped_and_that_is_recorded(): void
    {
        $key = 'testing.overlaps.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $ran = false;
        $event = $this->app->make(Schedule::class)->call(static function () use (&$ran): void {
            $ran = true;
        })->name($key)->everyMinute()->withoutOverlapping();
        $event->mutex->create($event);
        $this->travelTo(now()->utc()->addYear()->addDays(3)->setTime(3, 7));

        $this->runCommand('schedule:run');
        $event->mutex->forget($event);
        $this->runCommand('schedule:run');

        $this->assertTrue($ran, 'Once its run before let go, it ran.');
        $this->assertSame(['skipped', 'succeeded'], DB::table('scheduler_runs')->where('job', $key)->orderBy('id')->pluck('state')->all());
        $this->assertStringStartsWith('Skipped', (string) DB::table('scheduler_runs')->where('job', $key)->where('state', 'skipped')->value('error'));
    }

    public function test_a_background_run_is_ended_by_the_process_that_finishes_it(): void
    {
        $key = 'testing:background-'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $events = $this->app->make(Events::class);
        $schedule = $this->app->make(Schedule::class);
        $succeeding = $schedule->command($key)->runInBackground();
        $failing = $schedule->command($key.'-fails')->runInBackground();

        foreach ([$succeeding, $failing] as $event) {
            $events->dispatch(new ScheduledTaskStarting($event));
            $events->dispatch(new ScheduledTaskFinished($event, 0.01));
        }
        $whileRunning = DB::table('scheduler_runs')->whereIn('job', [$key, $key.'-fails'])->pluck('state')->all();
        $succeeding->exitCode = 0;
        $failing->exitCode = 3;
        $events->dispatch(new ScheduledBackgroundTaskFinished($succeeding));
        $events->dispatch(new ScheduledBackgroundTaskFinished($failing));

        $this->assertSame(['running', 'running'], $whileRunning);
        $this->assertSame(['succeeded', null], $this->statusOf($key));
        $this->assertSame(['failed', 'It exited with code 3.'], $this->statusOf($key.'-fails'));
    }

    public function test_a_built_in_job_run_by_hand_gets_its_run_row(): void
    {
        $key = 'testing.byHand.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $schedule = $this->app->make(Schedule::class);
        $ran = 0;
        $schedule->call(static function () use (&$ran): void {
            $ran++;
        })->name($key)->weekly();
        $schedule->call(static function (): void {
            throw new \RuntimeException('The job broke by hand.');
        })->name($key.'.fails')->weekly();

        [$succeeded, $output] = $this->runCommand('mh:scheduling:run-job', ['job' => $key]);
        [$failed] = $this->runCommand('mh:scheduling:run-job', ['job' => $key.'.fails']);
        [$unknown] = $this->runCommand('mh:scheduling:run-job', ['job' => $key.'.none']);

        $this->assertSame([0, 1, 1, 1], [$succeeded, $ran, $failed, $unknown], $output);
        $this->assertSame(['succeeded', null], $this->statusOf($key));
        $this->assertSame(['failed', 'The job broke by hand.'], $this->statusOf($key.'.fails'));
    }

    public function test_in_the_tick_a_built_in_job_runs_in_a_process_of_its_own_which_writes_its_row(): void
    {
        $key = 'testing.ownProcess.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $schedule = $this->app->make(Schedule::class);
        $ran = false;
        $builtIn = $schedule->call(static function () use (&$ran): void {
            $ran = true;
        })->name($key)->dailyAt('03:00')->timezone('America/Chicago');

        $this->app->make(BuiltInJobProcesses::class)->addTo($schedule);

        $paired = array_values(array_filter($schedule->events(), static fn (object $event): bool => ($event->description ?? null) === BuiltInJobProcesses::DESCRIPTION_PREFIX.$key));
        $this->assertCount(1, $paired);
        $this->assertSame([false, '0 3 * * *', 'America/Chicago'], [$paired[0]->runInBackground, $paired[0]->expression, $paired[0]->timezone], 'Its process is waited for before the next job starts.');
        $this->assertStringContainsString(RunBuiltInJobCommand::NAME, (string) $paired[0]->command);
        $this->assertStringContainsString($key, (string) $paired[0]->command);
        $this->assertSame([false, true], [$builtIn->filtersPass($this->app), $paired[0]->filtersPass($this->app)], 'The tick skips the job itself and starts its process.');
        $this->app->make(Events::class)->dispatch(new ScheduledTaskStarting($paired[0]));
        $this->assertSame(0, DB::table('scheduler_runs')->where('job', 'like', '%'.$key.'%')->count(), 'Starting the process writes no row.');
        [$exit, $output] = $this->runCommand(RunBuiltInJobCommand::NAME, ['job' => $key]);
        $this->assertSame(0, $exit, $output);
        $this->assertTrue($ran);
        $this->assertSame(['succeeded', null], $this->statusOf($key));
    }

    public function test_a_run_left_running_past_its_limit_is_ended_failed_by_the_watch_and_reported_once(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $key = 'testing.died.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $this->travelTo(now()->utc()->addYear()->addDays(4)->setTime(1, 0));
        $this->app->make(SchedulerRuns::class)->start($key);
        $reports = static fn (): int => count(array_filter($log->entries(), static fn (array $record): bool => $record['level'] === 'error' && ($record['context']['job'] ?? null) === $key));

        $this->travel(StuckSchedulerRuns::DEFAULT_MINUTES - 1)->minutes();
        $this->runCommand(RunBuiltInJobCommand::NAME, ['job' => 'jobQueue.stuckJobWatch']);
        $early = [$this->statusOf($key)[0], $reports()];
        $this->travel(2)->minutes();
        $this->runCommand(RunBuiltInJobCommand::NAME, ['job' => 'jobQueue.stuckJobWatch']);
        $this->runCommand(RunBuiltInJobCommand::NAME, ['job' => 'jobQueue.stuckJobWatch']);

        $this->assertSame(['running', 0], $early);
        $this->assertSame(['failed', StuckSchedulerRuns::ERROR], $this->statusOf($key));
        $this->assertNotNull(DB::table('scheduler_runs')->where('job', $key)->value('ended_at'));
        $this->assertSame(1, $reports(), 'Reported once.');
    }

    public function test_the_purge_removes_the_rows_of_runs_started_more_than_a_week_ago(): void
    {
        $runs = $this->app->make(SchedulerRuns::class);
        $old = 'testing.old.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $recent = 'testing.recent.'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $this->travelTo(now()->subDays(SchedulerRuns::KEEP_DAYS)->subMinute());
        $runs->finish($runs->start($old), null);
        $this->travelBack();
        $this->travelTo(now()->subDays(SchedulerRuns::KEEP_DAYS)->addMinute());
        $runs->finish($runs->start($recent), null);
        $this->travelBack();

        $this->app->make(Dispatcher::class)->dispatchNow(new PurgeSchedulerRuns);

        $this->assertSame(0, DB::table('scheduler_runs')->where('job', $old)->count());
        $this->assertSame(1, DB::table('scheduler_runs')->where('job', $recent)->count());
    }

    /**
     * The state and the error of a job's one run row.
     *
     * @param  string  $job  The job's key.
     * @return array{0: string, 1: ?string}
     */
    private function statusOf(string $job): array
    {
        $row = DB::table('scheduler_runs')->where('job', $job)->first();
        $this->assertNotNull($row);
        $this->assertInstanceOf(\stdClass::class, $row);

        return [(string) $row->state, $row->error === null ? null : (string) $row->error];
    }
}
