<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Services\JobQueue\JobQueueItems;
use App\Services\Scheduling\SchedulerRuns;
use App\Services\System\Health;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;

/**
 * The operation readHealth (docs/design.md OPS-4, OPS-10): public, for monitoring, and it says whether the
 * server can do its work and nothing else. It says failing when its database does not answer, when the
 * scheduler has stopped ticking, and when a job has waited on the queue with no worker taking it; the log
 * says which.
 *
 * The run's database keeps the scheduler runs and the jobs every other class left, so a test sets the
 * clock against them: before all of them for a queue with nothing overdue, after all of them for a
 * scheduler that has gone quiet.
 */
final class ReadHealthTest extends SystemTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->app->forgetInstance(Health::class);
        $this->app->forgetInstance(SchedulerRuns::class);
    }

    public function test_it_answers_anyone_with_its_status_and_nothing_else(): void
    {
        $this->beforeEverything();
        $this->tick();

        $response = $this->callOperation('GET', '/api/v1/health');

        $response->assertStatus(200)->assertExactJson(['status' => 'ok']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_person_signed_in_is_answered_the_same(): void
    {
        $this->beforeEverything();
        $this->tick();
        [, $as] = $this->person();

        $this->callOperation('GET', '/api/v1/health', headers: $as)->assertStatus(200)->assertExactJson(['status' => 'ok']);
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $this->callOperation('GET', '/api/v1/health?verbose=yes')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['verbose']]]);
    }

    public function test_a_scheduler_that_has_started_no_run_for_longer_than_allowed_is_failing(): void
    {
        $this->afterEverything();
        $this->tick();
        $this->travel(SystemSettings::DEFAULT_HEALTH_SCHEDULER_QUIET_SECONDS + 60)->seconds();

        $this->callOperation('GET', '/api/v1/health')->assertStatus(200)->assertExactJson(['status' => 'failing']);

        $this->assertStringStartsWith('The scheduler has started no run since', $this->reasons()[0] ?? '');
    }

    public function test_a_job_due_on_the_queue_that_no_worker_takes_for_longer_than_allowed_is_failing(): void
    {
        AuditTestTables::ensure();
        $this->beforeEverything();
        $queue = 'health-'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('waiting-'.$queue))->onQueue($queue)));
        $this->tick();
        $this->callOperation('GET', '/api/v1/health')->assertExactJson(['status' => 'ok']);
        $this->travel(SystemSettings::DEFAULT_HEALTH_WORKER_WAIT_SECONDS + 60)->seconds();
        $this->tick();

        $this->callOperation('GET', '/api/v1/health')->assertStatus(200)->assertExactJson(['status' => 'failing']);

        $reasons = $this->reasons();
        $this->assertCount(1, $reasons, 'The scheduler ticked, so the worker alone is the reason.');
        $this->assertStringContainsString('no worker has taken it', $reasons[0]);
    }

    public function test_work_queued_behind_a_live_worker_is_a_backlog_and_not_a_stopped_worker(): void
    {
        AuditTestTables::ensure();
        $this->beforeEverything();
        $queue = 'health-'.$this->ids->next()->value;
        DB::transaction(function () use ($queue): void {
            $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('taken-'.$queue))->onQueue($queue));
            $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('behind-'.$queue))->onQueue($queue));
        });
        $this->travel(SystemSettings::DEFAULT_HEALTH_WORKER_WAIT_SECONDS + 60)->seconds();
        $this->assertNotNull($this->app->make(QueueFactory::class)->connection()->pop($queue), 'A worker takes the first job and is still at it.');
        $this->tick();

        $this->callOperation('GET', '/api/v1/health')->assertStatus(200)->assertExactJson(['status' => 'ok']);

        $this->travel(JobQueueItems::WORKER_TIMEOUT_SECONDS + 60)->seconds();
        $this->tick();
        $this->callOperation('GET', '/api/v1/health')->assertExactJson(['status' => 'failing']);
        $this->assertStringContainsString('no worker has taken it', $this->reasons()[0] ?? '', 'A claim older than its job\'s limit is no live worker.');
    }

    public function test_a_worker_killed_while_holding_a_job_stops_its_queue_once_the_jobs_limit_has_passed(): void
    {
        AuditTestTables::ensure();
        $this->beforeEverything();
        $queue = 'health-'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('held-'.$queue))->onQueue($queue)));
        $this->assertNotNull($this->app->make(QueueFactory::class)->connection()->pop($queue), 'A worker takes the job and is killed holding it.');
        $this->tick();
        $this->callOperation('GET', '/api/v1/health')->assertExactJson(['status' => 'ok']);

        $this->travel(JobQueueItems::WORKER_TIMEOUT_SECONDS + SystemSettings::DEFAULT_HEALTH_WORKER_WAIT_SECONDS + 120)->seconds();
        $this->tick();

        $this->callOperation('GET', '/api/v1/health')->assertStatus(200)->assertExactJson(['status' => 'failing']);
        $this->assertStringContainsString('no worker has taken it', $this->reasons()[0] ?? '', 'Long before the queue would hand the job on, its claim counts for nothing.');
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), JobQueueItems::WORKER_TIMEOUT_SECONDS + SystemSettings::DEFAULT_HEALTH_WORKER_WAIT_SECONDS + 120);
    }

    public function test_the_workers_leave_the_time_limit_of_a_job_as_queue_work_has_it(): void
    {
        $commands = [
            (string) file_get_contents(base_path('../dev/workerEntrypoint.sh')),
            (string) file_get_contents(base_path('../production/compose.yml')),
        ];

        foreach ($commands as $command) {
            $this->assertStringContainsString('queue:work', $command);
            $this->assertStringNotContainsString('--timeout', $command, 'A claim is judged by the limit queue:work gives a job that declares none.');
        }
        $this->assertSame(60, JobQueueItems::WORKER_TIMEOUT_SECONDS, 'queue:work gives a job sixty seconds unless told otherwise.');
    }

    public function test_a_fault_of_its_own_is_reported_as_itself_and_not_as_a_database_that_does_not_answer(): void
    {
        $this->beforeEverything();
        $this->tick();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $values[SystemSettings::HEALTH_SCHEDULER_QUIET_SECONDS] = 'a setting read wrong';
        $this->app->instance(SettingsReader::class, new StaticSettings($values));
        $this->app->forgetInstance(Health::class);

        $this->callOperation('GET', '/api/v1/health')->assertStatus(200)->assertExactJson(['status' => 'failing']);

        $errors = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame(\LogicException::class, $errors[0]['context']['exception']);
        $this->assertStringContainsString('is not a whole number', (string) $errors[0]['context']['reason']);
        $this->assertNotContains('The database does not answer.', $this->reasons());
    }

    public function test_a_database_that_does_not_answer_is_answered_failing_by_the_address_itself(): void
    {
        $name = (string) config('database.default');
        $host = config("database.connections.{$name}.host");
        config(["database.connections.{$name}.host" => sys_get_temp_dir().'/no-database-here']);
        DB::purge($name);
        try {
            // Called around the base class's check of the answer: the failure stops the request before it
            // finds its route, and that check reads what a route declares.
            $response = $this->call('GET', '/api/v1/health');
        } finally {
            config(["database.connections.{$name}.host" => $host]);
            DB::purge($name);
        }

        $response->assertStatus(200)->assertExactJson(['status' => 'failing']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', (string) $response->headers->get('MH-Request-Id'));
    }

    /**
     * Set the clock to a day before every scheduler run and every job any test has left, so nothing on
     * the queue is yet due and the newest run is not older than now.
     */
    private function beforeEverything(): void
    {
        $moments = [CarbonImmutable::now()->getTimestamp()];
        $started = DB::table('scheduler_runs')->min('started_at');
        if (is_string($started)) {
            $moments[] = CarbonImmutable::parse($started)->getTimestamp();
        }
        $available = DB::table('jobs')->min('available_at');
        if ($available !== null) {
            $moments[] = (int) $available;
        }
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(min($moments))->subDay());
    }

    /**
     * Set the clock to a day after every scheduler run any test has left.
     */
    private function afterEverything(): void
    {
        $moments = [CarbonImmutable::now()->getTimestamp()];
        $started = DB::table('scheduler_runs')->max('started_at');
        if (is_string($started)) {
            $moments[] = CarbonImmutable::parse($started)->getTimestamp();
        }
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(max($moments))->addDay());
    }

    /**
     * Record a run of the scheduler now, as a tick does.
     */
    private function tick(): void
    {
        $runs = $this->app->make(SchedulerRuns::class);
        $runs->finish($runs->start('healthTest.tick'), null);
    }

    /**
     * The reasons the last failing answer was logged with.
     *
     * @return list<string>
     */
    private function reasons(): array
    {
        $reasons = [];
        foreach ($this->log->entries() as $entry) {
            if ($entry['message'] === 'The health address answers failing') {
                /** @var list<string> $given */
                $given = $entry['context']['reasons'];
                $reasons = $given;
            }
        }

        return $reasons;
    }
}
