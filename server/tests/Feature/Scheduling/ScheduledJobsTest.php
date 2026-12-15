<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\DeferredStepState;
use App\Enums\Scheduling\Schedule as ScheduleName;
use App\Jobs\Scheduling\PurgeSchedulerRuns;
use App\Jobs\Scheduling\RunDeferredSteps;
use App\Models\People\Person;
use App\Models\Scheduling\ScheduledJob;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\MigrationCatalogue;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Scheduling\ScheduledJobRunner;
use App\Services\Scheduling\ScheduledJobs;
use App\Services\Scheduling\SchedulerRuns;
use App\Support\ActedBy;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Database\Fixtures\PersonFixture;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\FakeActorContext;
use Tests\Support\Scheduling\NotSchedulableJob;
use Tests\Support\Scheduling\RecordingSchedulableJob;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * Jobs a person schedules (docs/design.md OPS-12, D134, AUD-4, OPS-11): each row is added to Laravel's
 * schedule on its schedule; its run is the system's doing at that person's request; a one-off row runs in
 * the background and is then removed; nothing that does not declare itself schedulable ever runs,
 * whatever a row says; and a migration's deferred steps are scheduled as a one-off row that the next
 * tick runs.
 *
 * A row a test leaves is on a schedule no other test's tick fires, or is removed by the test that made it.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ScheduledJobsTest extends TestCase
{
    /** How long the processes a tick starts in the background are waited for, in seconds. */
    private const int BACKGROUND_DEADLINE_SECONDS = 60;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->app->make(SchedulableJobs::class)->register(RecordingSchedulableJob::class);
    }

    public function test_where_the_log_is_the_containers_output_a_rows_background_run_writes_to_the_containers_standard_error(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $row = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Weekly);
        $stream = sys_get_temp_dir().'/containerError'.bin2hex(random_bytes(4));
        $events = new ScheduledJobEvents(
            $this->app->make(ScheduledJobs::class),
            $this->app->make(SettingsReader::class),
            $this->app->make(ClockInterface::class),
            $this->app->make(LoggerInterface::class),
            $stream,
        );
        $schedule = new Schedule;

        $events->addTo($schedule);

        $built = $this->sessionOf($schedule, $row)->buildCommand();
        $this->assertStringContainsString(RunScheduledJobCommand::NAME." '{$row->public_id}' >> '{$stream}' 2>&1 ;", $built, 'The run\'s own output and log are appended to the stream, not thrown away.');
        $this->removeRows([$row]);
    }

    public function test_where_the_log_goes_to_a_file_a_rows_background_output_is_laravels_own(): void
    {
        $this->assertSame('file', config('logging.default'));
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $row = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Weekly);

        $event = $this->sessionOf($this->app->make(Schedule::class), $row);

        $this->assertSame($event->getDefaultOutput(), $event->output, 'The log has its own file, and the run writes its lines there.');
        $this->removeRows([$row]);
    }

    public function test_each_row_is_added_to_the_schedule_on_its_schedule_in_the_background_and_a_one_off_once_due(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $this->travelTo(now()->utc()->startOfSecond());
        $rows = [];
        foreach (ScheduleName::cases() as $name) {
            $rows[$name->value] = $this->scheduleRow('scheduling.purgeRuns', $name, $name === ScheduleName::Once ? now()->subMinute()->toDateTimeImmutable() : null);
        }
        $later = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Once, now()->addMinute()->toDateTimeImmutable());

        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $events[(string) $event->description] = $event;
        }

        $expected = [
            'minutely' => ['* * * * *', 'UTC'], '10minutely' => ['*/10 * * * *', 'UTC'], 'once' => ['* * * * *', 'UTC'],
            'hourly' => ['0 * * * *', 'UTC'], 'daily' => ['0 0 * * *', $this->app->make(ScheduledJobEvents::class)->organizationTimeZone()], 'midnight' => ['0 0 * * *', 'UTC'],
            'morning' => ['0 8 * * *', 'UTC'], 'weekly' => ['0 0 * * 0', 'UTC'],
        ];
        foreach ($rows as $name => $row) {
            $event = $events[ScheduledJobEvents::descriptionOf($row->public_id)] ?? null;
            $this->assertInstanceOf(Event::class, $event, "The {$name} row is on the schedule.");
            $zone = $event->timezone;
            $this->assertSame($expected[$name], [$event->expression, $zone instanceof \DateTimeZone ? $zone->getName() : $zone]);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertSame($row->schedule->periodMinutes(), $event->expiresAt);
            $this->assertTrue($event->runInBackground, 'No row holds up the tick.');
            $this->assertStringContainsString(RunScheduledJobCommand::NAME." '{$row->public_id}'", (string) $event->command);
        }
        $this->assertArrayNotHasKey(ScheduledJobEvents::descriptionOf($later->public_id), $events, 'A one-off row is added once its time has come.');

        $this->removeRows([...array_values($rows), $later]);
    }

    public function test_daily_is_midnight_in_the_organizations_time_zone_for_a_row_and_for_a_built_in_job(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $values[SystemSettings::ORGANIZATION_TIME_ZONE] = 'America/Chicago';
        $this->swap(SettingsReader::class, new StaticSettings($values));
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $row = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Daily);
        $schedule = $this->app->make(Schedule::class);
        $builtIn = 'testing.daily.'.$this->newId();
        $schedule->call(static function (): void {})->name($builtIn)->daily()->timezone('America/Chicago');
        $this->removeRows([$row]);

        $timezones = [];
        foreach ($schedule->events() as $event) {
            $timezones[(string) $event->description] = $event->timezone;
        }
        $jobs = $this->app->make(BuiltInSchedule::class)->jobs();

        $this->assertSame('America/Chicago', $timezones[ScheduledJobEvents::descriptionOf($row->public_id)]);
        $this->assertSame(['daily', '00:00', 'America/Chicago'], [$jobs[$builtIn]?->frequency->value, $jobs[$builtIn]?->time, $jobs[$builtIn]?->timeZone]);
        $this->assertSame(['daily', '00:00', 'UTC'], [$jobs[PurgeSchedulerRuns::key()]?->frequency->value, $jobs[PurgeSchedulerRuns::key()]?->time, $jobs[PurgeSchedulerRuns::key()]?->timeZone]);
    }

    public function test_a_run_is_the_systems_doing_for_the_person_who_scheduled_it_and_a_one_off_row_is_then_removed(): void
    {
        $personId = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person())->public_id;
        $name = 'run-'.$this->newId();
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($personId));
        $row = $this->scheduleRow('testing.recordThing', ScheduleName::Once, now()->subMinute()->toDateTimeImmutable(), ['name' => $name]);
        $this->app->make(ActorContext::class)->forget();

        [$exitCode, $output] = $this->runCommand(RunScheduledJobCommand::NAME, ['scheduledJobId' => $row->public_id]);

        $this->assertSame(0, $exitCode, $output);
        $thing = DB::table('audit_test_things')->where('name', $name)->first();
        $this->assertNotNull($thing);
        $entry = DB::table('audit_entries')->where('record_type', 'auditedThing')->where('record_public_id', $thing->public_id)->first();
        $this->assertNotNull($entry);
        $this->assertSame(['job', 'system', null, $personId, 'scheduledJob:'.$row->public_id],
            [$entry->actor_origin, $entry->actor_type, $entry->actor_person_id, $entry->for_person_id, $entry->cause]);
        $this->assertSame(0, DB::table('scheduled_jobs')->where('public_id', $row->public_id)->count(), 'A one-off row is removed after its run.');
        $removal = DB::table('audit_entries')->where('record_type', 'scheduledJob')->where('record_public_id', $row->public_id)->where('action', 'deleted')->first();
        $this->assertNotNull($removal);
        $this->assertSame(['system', $personId], [$removal->actor_type, $removal->for_person_id]);
        $run = DB::table('scheduler_runs')->where('scheduled_job_id', $row->public_id)->first();
        $this->assertNotNull($run);
        $this->assertSame(['testing.recordThing', 'succeeded', getmypid()], [$run->job, $run->state, (int) $run->process_id]);
        $this->assertNull($this->app->make(ActorContext::class)->current(), 'The run\'s actor does not outlast the run.');
    }

    public function test_a_job_that_fails_is_recorded_failed_and_a_repeating_row_stays(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $row = $this->scheduleRow('testing.recordThing', ScheduleName::Morning, null, ['name' => 'fail']);

        [$exitCode] = $this->runCommand(RunScheduledJobCommand::NAME, ['scheduledJobId' => $row->public_id]);

        $this->assertSame(1, $exitCode);
        $run = DB::table('scheduler_runs')->where('scheduled_job_id', $row->public_id)->first();
        $this->assertNotNull($run);
        $this->assertSame(['failed', 'The job was told to fail.'], [$run->state, $run->error]);
        $this->assertSame(1, DB::table('scheduled_jobs')->where('public_id', $row->public_id)->count());
    }

    public function test_a_row_written_around_the_service_never_runs_a_job_that_does_not_declare_itself_schedulable(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $rows = DB::transaction(static fn (): array => array_map(static function (array $columns): ScheduledJob {
            $row = new ScheduledJob(['schedule' => ScheduleName::Morning, 'run_at' => null, 'scheduled_by_person' => null, ...$columns]);
            $row->save();

            return $row;
        }, [
            ['job' => NotSchedulableJob::class, 'parameters' => []],
            ['job' => 'testing.noSuchJob', 'parameters' => []],
            ['job' => 'testing.recordThing', 'parameters' => ['name' => 'around', 'command' => 'rm -rf /']],
            ['job' => 'testing.recordThing', 'parameters' => []],
        ]));
        NotSchedulableJob::$made = false;
        $shellId = '--;touch '.sys_get_temp_dir().'/'.$this->newId();
        $shellRow = DB::transaction(static function () use ($shellId): ScheduledJob {
            $row = new ScheduledJob(['job' => 'scheduling.purgeRuns', 'schedule' => ScheduleName::Minutely, 'run_at' => null, 'parameters' => [], 'scheduled_by_person' => null]);
            $row->public_id = $shellId;
            $row->save();

            return $row;
        });

        $commands = array_map(static fn (Event $event): string => (string) $event->command, $this->app->make(Schedule::class)->events());
        $this->assertSame([], array_filter($commands, static fn (string $command): bool => str_contains($command, $shellId)), 'A row whose id is not a public id is not on the schedule.');
        $this->removeRows([$shellRow]);
        foreach ($rows as $row) {
            [$exitCode] = $this->runCommand(RunScheduledJobCommand::NAME, ['scheduledJobId' => $row->public_id]);
            $this->assertSame(1, $exitCode);
            $run = DB::table('scheduler_runs')->where('scheduled_job_id', $row->public_id)->first();
            $this->assertNotNull($run);
            $this->assertSame('failed', $run->state);
            $this->assertStringStartsWith('Refused:', (string) $run->error);
        }
        $this->assertFalse(NotSchedulableJob::$made, 'A class that does not declare itself schedulable is never made.');
        $this->assertSame(0, DB::table('audit_test_things')->where('name', 'around')->count());
    }

    public function test_a_repeating_row_still_running_when_due_again_is_recorded_skipped_and_a_one_off_is_not(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $repeating = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Morning);
        $once = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Once, now()->subMinute()->toDateTimeImmutable());
        $events = $this->app->make(Events::class);

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (in_array($event->description, [ScheduledJobEvents::descriptionOf($repeating->public_id), ScheduledJobEvents::descriptionOf($once->public_id)], true)) {
                $event->mutex->create($event);
                $events->dispatch(new ScheduledTaskSkipped($event, ScheduledTaskSkipReason::ConditionNotMet));
                $event->mutex->forget($event);
            }
        }

        $this->assertSame(['skipped'], DB::table('scheduler_runs')->where('scheduled_job_id', $repeating->public_id)->pluck('state')->all());
        $this->assertSame(0, DB::table('scheduler_runs')->where('scheduled_job_id', $once->public_id)->count());
        $this->removeRows([$once]);
    }

    public function test_the_deferred_steps_of_a_migration_given_with_a_path_are_run_by_the_upgrade_since_the_scheduler_cannot_see_it(): void
    {
        $migration = '2026_11_13_900001_scheduling_deferred_probe';

        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [__DIR__.'/migrations/deferred']]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString("The migration {$migration} is not in the application's migrations folder", $output);
        $this->assertStringContainsString("The deferred steps of {$migration} were run now", $output);
        $this->assertSame(['step'], DB::table('scheduling_deferred_probe')->pluck('written_by')->all());
        $states = array_map(static fn (object $step): DeferredStepState => $step->state, $this->app->make(DeferredStepStore::class)->rows($migration));
        $this->assertSame([DeferredStepState::Succeeded, DeferredStepState::Succeeded], $states);
        $this->assertSame(0, DB::table('scheduled_jobs')->where('job', RunDeferredSteps::key())->where('parameters', 'like', '%'.$migration.'%')->count(), 'Nothing is left for a tick that would not find it.');
    }

    public function test_a_scheduled_deferred_run_of_a_migration_that_has_not_applied_runs_nothing(): void
    {
        $migration = '2026_11_13_900002_scheduling_pending_probe';
        $this->assertTrue($this->app->make(MigrationCatalogue::class)->addFolders([__DIR__.'/migrations/pending']));
        $this->assertContains($migration, $this->app->make(MigrationCatalogue::class)->pending());

        try {
            $this->app->make(Dispatcher::class)->dispatchNow(new RunDeferredSteps($migration));
            $this->fail('The run is refused.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('has not applied', $refused->getMessage());
        }

        $this->assertSame([], $this->app->make(DeferredStepStore::class)->rows($migration), 'No step was recorded or run.');
    }

    public function test_a_due_one_off_row_runs_once_in_a_process_of_its_own_and_is_gone_afterwards(): void
    {
        $runs = $this->app->make(SchedulerRuns::class);
        $old = 'testing.old.'.$this->newId();
        $this->travelTo(now()->subDays(SchedulerRuns::KEEP_DAYS)->subHour());
        $runs->finish($runs->start($old), null);
        $this->travelBack();
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $row = $this->scheduleRow(PurgeSchedulerRuns::key(), ScheduleName::Once, now()->subMinute()->toDateTimeImmutable());
        $this->app->make(ActorContext::class)->forget();

        [[$first, $firstOutput], [$second, $secondOutput]] = $this->untilTheBackgroundEnds(fn (): array => [$this->runCommand('schedule:run'), $this->runCommand('schedule:run')]);
        $run = $this->endedRun($row->public_id);

        $this->assertSame([0, 0], [$first, $second], $firstOutput.$secondOutput);
        $this->assertSame([PurgeSchedulerRuns::key(), 'succeeded'], [$run->job, $run->state]);
        $this->assertNotSame(getmypid(), (int) $run->process_id, 'The row ran in a process of its own.');
        $this->assertSame(1, DB::table('scheduler_runs')->where('scheduled_job_id', $row->public_id)->count(), 'The second tick did not start it again.');
        $this->assertSame(0, DB::table('scheduled_jobs')->where('public_id', $row->public_id)->count(), 'The row is gone.');
        $this->assertSame(0, DB::table('scheduler_runs')->where('job', $old)->count(), 'The job did its work.');
    }

    public function test_a_row_another_process_is_running_is_skipped(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $row = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Morning);
        $locks = $this->app->make(NamedLock::class);
        $this->assertTrue($locks->acquireForSession(ScheduledJobRunner::LOCK_PREFIX.$row->public_id, 0));

        $result = Process::path(base_path())->run([PHP_BINARY, 'artisan', RunScheduledJobCommand::NAME, $row->public_id]);
        $locks->releaseForSession(ScheduledJobRunner::LOCK_PREFIX.$row->public_id);
        $this->removeRows([$row]);

        $this->assertSame(0, $result->exitCode(), $result->errorOutput());
        $this->assertSame(['skipped'], DB::table('scheduler_runs')->where('scheduled_job_id', $row->public_id)->pluck('state')->all());
    }

    #[Group('slow')]
    public function test_a_repeating_row_runs_in_a_process_of_its_own_when_the_tick_comes(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person($this->newId()));
        $row = $this->scheduleRow('scheduling.purgeRuns', ScheduleName::Hourly);
        $this->app->make(ActorContext::class)->forget();
        $this->travelTo(now()->utc()->addYear()->addDays(4)->setTime(5, 0));

        [$exitCode, $output] = $this->untilTheBackgroundEnds(fn (): array => $this->runCommand('schedule:run'));
        $run = $this->endedRun($row->public_id);
        $this->removeRows([$row]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(['scheduling.purgeRuns', 'succeeded'], [$run->job, $run->state]);
        $this->assertNotSame(getmypid(), (int) $run->process_id, 'The row ran in a process of its own.');
    }

    /**
     * Schedule a row through the service, in a transaction, as the actor set.
     *
     * @param  string  $job  The job's key.
     * @param  ScheduleName  $schedule  Its schedule.
     * @param  ?\DateTimeImmutable  $runAt  A one-off's time.
     * @param  array<string, string|int|float|bool>  $parameters  Its arguments.
     */
    private function scheduleRow(string $job, ScheduleName $schedule, ?\DateTimeImmutable $runAt = null, array $parameters = []): ScheduledJob
    {
        $actor = $this->app->make(ActorContext::class)->current();
        $person = $actor?->personId === null ? null : $this->app->make(PersonRepository::class)->find($actor->personId);
        $row = DB::transaction(fn (): ScheduledJob|Refusal => $this->app->make(ScheduledJobs::class)->schedule($job, $schedule, $runAt, $parameters, ActedBy::personOrSystem($person)));
        $this->assertInstanceOf(ScheduledJob::class, $row);

        return $row;
    }

    /**
     * The event a schedule holds for a row.
     *
     * @param  Schedule  $schedule  The schedule.
     * @param  ScheduledJob  $row  The row.
     */
    private function sessionOf(Schedule $schedule, ScheduledJob $row): Event
    {
        foreach ($schedule->events() as $event) {
            if ($event->description === ScheduledJobEvents::descriptionOf($row->public_id)) {
                return $event;
            }
        }
        $this->fail('The row is not on the schedule.');
    }

    /**
     * Remove rows this test made, so that no other test's tick runs them.
     *
     * @param  list<ScheduledJob>  $rows  The rows.
     */
    private function removeRows(array $rows): void
    {
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person($this->newId()), fn (): mixed => DB::transaction(function () use ($rows): bool {
            foreach ($rows as $row) {
                $this->app->make(ScheduledJobs::class)->remove($row);
            }

            return true;
        }));
    }

    /**
     * Run ticks, and wait until every process they started in the background has ended. Each such
     * process inherits one end of a socket this test holds, so once the test closes its own copy the
     * other end reads its end of file when the last of them exits: a wait on the processes themselves,
     * with a deadline, and never a reading of the table in a loop.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $ticks  The ticks.
     * @return TResult What the ticks gave.
     */
    private function untilTheBackgroundEnds(\Closure $ticks): mixed
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$held, $watched] = $pair;
        try {
            $result = $ticks();
        } finally {
            fclose($held);
        }
        $read = [$watched];
        $write = null;
        $except = null;
        $ended = stream_select($read, $write, $except, self::BACKGROUND_DEADLINE_SECONDS) === 1 && fread($watched, 1) === '';
        fclose($watched);
        $this->assertTrue($ended, 'Every process the tick started in the background ended within the deadline.');

        return $result;
    }

    /**
     * The ended run of a row whose background process has ended.
     *
     * @param  string  $publicId  The row's public id.
     */
    private function endedRun(string $publicId): \stdClass
    {
        $run = DB::table('scheduler_runs')->where('scheduled_job_id', $publicId)->whereNotNull('ended_at')->first();
        $this->assertInstanceOf(\stdClass::class, $run, "The background run of {$publicId} has ended.");

        return $run;
    }

    /**
     * A new public id.
     */
    private function newId(): string
    {
        return $this->app->make(PublicIdGenerator::class)->next()->value;
    }
}
