<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\DatabaseHostDisk;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\DeferredStepType;
use App\Http\Requests\System\ListMigrationsRequest;
use App\Services\Database\DeferredStepRunner;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\DiskGuard;
use App\Services\Database\MigrationCatalogue;
use App\Services\Scheduling\SchedulerRuns;
use App\Services\System\Health;
use App\Support\Backups\CheckoutVersion;
use App\Support\Database\DeferredStep;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\FakeDatabaseHostDisk;
use Tests\Support\JobQueue\WriteThingJob;

/**
 * The operations readSystemStatus and listMigrations (docs/design.md ADM-17, OPS-4, OPS-11): who may read
 * them, where the migrations and their deferred steps stand, the free disk, and the scheduler's and the
 * queue's health as the health address decides it.
 *
 * The run's database keeps every migration, step, scheduler run and job other tests left, so a test names
 * its own migrations under names no real one has, sorting after every real one, and sets the clock
 * against what is left as the tests of the health address do.
 */
final class ReadSystemStatusTest extends SystemTestCase
{
    private FakeDatabaseHostDisk $disk;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = new FakeDatabaseHostDisk(100 * 1073741824);
        $this->swap(DatabaseHostDisk::class, $this->disk);
        $this->app->forgetInstance(Health::class);
        $this->app->forgetInstance(SchedulerRuns::class);
    }

    /**
     * Call an operation, and forget the list's form request as the base class forgets its own.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListMigrationsRequest::class);

        return $response;
    }

    public function test_a_caller_without_the_permission_to_read_the_jobs_is_refused(): void
    {
        [, $without] = $this->person([Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        foreach (['/api/v1/systemStatus', '/api/v1/migrations'] as $path) {
            $this->callOperation('GET', $path, headers: $without)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.job.view');
        }
    }

    public function test_it_answers_a_database_up_to_date_marked_not_to_be_stored_and_the_plugins_only_to_who_may_see_them(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        [, $withPlugins] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->disk->freeBytes = 7 * 1073741824;

        $status = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $list = $this->callOperation('GET', '/api/v1/migrations', headers: $as);
        $plugins = $this->callOperation('GET', '/api/v1/systemStatus', headers: $withPlugins);

        $status->assertStatus(200);
        $this->assertRespondsAsDeclared($status);
        $this->assertSame('no-store', $status->headers->get('Cache-Control'));
        $this->assertSame('no-store', $list->headers->get('Cache-Control'));
        $this->assertArrayNotHasKey('plugins', (array) $status->json());
        $this->assertSame(['waitingCount', 'settingsWaitingCount'], array_keys((array) $plugins->json('plugins')));
        $this->assertSame($this->app->make(CheckoutVersion::class)->commit(), $status->json('version'));
        $this->assertTrue($status->json('database.upToDate'));
        $this->assertSame([0, []], [$status->json('database.waitingCount'), $status->json('database.waiting')]);
        $this->assertSame(DB::table('migrations')->count(), $status->json('database.appliedCount'));
        $this->assertSame((int) DB::table('migrations')->max('batch'), $status->json('database.lastUpgrade'));
        $this->assertSame([7 * 1073741824, $this->app->make(DiskGuard::class)->marginBytes()], [$status->json('database.freeDiskBytes'), $status->json('database.diskMarginBytes')]);
        $list->assertStatus(200);
        $this->assertRespondsAsDeclared($list);
    }

    public function test_a_migration_the_code_holds_and_has_not_applied_is_waiting_and_the_database_is_behind(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $this->app->make(MigrationCatalogue::class)->addFolders([__DIR__.'/migrations/waiting']);
        $name = '9999_12_31_000001_system_status_waiting';

        $status = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $waiting = $this->callOperation('GET', '/api/v1/migrations?state=waiting', headers: $as);
        $applied = $this->callOperation('GET', '/api/v1/migrations?state=applied&limit=200', headers: $as);

        $this->assertFalse($status->json('database.upToDate'));
        $this->assertSame([1, [$name]], [$status->json('database.waitingCount'), $status->json('database.waiting')]);
        $this->assertSame([['name' => $name, 'state' => 'waiting', 'upgrade' => null, 'inCode' => true, 'appliedAt' => null, 'stepsState' => null, 'steps' => []]], ApiTestCase::withoutTags($waiting->json('items')));
        $this->assertNull($waiting->json('nextCursor'));
        $this->assertNotContains($name, array_column((array) $applied->json('items'), 'name'));
    }

    public function test_each_step_is_shown_in_its_state_and_each_migrations_steps_stand_as_a_whole(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $store = $this->app->make(DeferredStepStore::class);
        $upgrade = (int) DB::table('migrations')->max('batch') + 1;
        $names = [];
        foreach (['failed', 'interrupted', 'running', 'waiting', 'succeeded'] as $case) {
            $names[$case] = $this->appliedWithoutItsFile('100000', $case, $upgrade);
            $store->record($names[$case], [DeferredStep::sql('Step one of '.$case, 'SELECT 1')]);
        }
        $store->markRunning($names['failed'], DeferredStepType::Step, 1);
        $store->markEnded($names['failed'], DeferredStepType::Step, 1, 'Step one failed: a statement was refused.');
        $store->markRunning($names['interrupted'], DeferredStepType::Step, 1);
        $store->markRunning($names['running'], DeferredStepType::Step, 1);
        $store->markRunning($names['succeeded'], DeferredStepType::Step, 1);
        $store->markEnded($names['succeeded'], DeferredStepType::Step, 1, null);
        $store->markRunning($names['succeeded'], DeferredStepType::Cleanup, 0);
        $store->markEnded($names['succeeded'], DeferredStepType::Cleanup, 0, null);
        $locks = $this->app->make(NamedLock::class);
        $this->assertTrue($locks->acquireForSession(DeferredStepRunner::lockName($names['running']), 0));
        try {
            $status = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
            $list = $this->callOperation('GET', '/api/v1/migrations?state=applied&limit=10', headers: $as);
            $failed = $this->callOperation('GET', '/api/v1/migrations?stepsState=failed&limit=200', headers: $as);
        } finally {
            $locks->releaseForSession(DeferredStepRunner::lockName($names['running']));
        }

        $this->assertRespondsAsDeclared($list);
        $rows = [];
        foreach ((array) $list->json('items') as $item) {
            $rows[$item['name']] = $item;
        }
        $expected = ['failed' => ['failed', 'failed'], 'interrupted' => ['interrupted', 'failed'], 'running' => ['running', 'running'], 'waiting' => ['waiting', 'waiting'], 'succeeded' => ['succeeded', 'succeeded']];
        foreach ($expected as $case => [$stepState, $stepsState]) {
            $row = $rows[$names[$case]] ?? null;
            $this->assertIsArray($row, $case);
            $this->assertSame(['applied', $upgrade, false, $stepsState], [$row['state'], $row['upgrade'], $row['inCode'], $row['stepsState']], $case);
            $this->assertSame([$stepState, 'step', 1, 'Step one of '.$case], [$row['steps'][0]['state'], $row['steps'][0]['type'], $row['steps'][0]['position'], $row['steps'][0]['description']], $case);
            $this->assertSame(['cleanup', null], [$row['steps'][1]['type'], $row['steps'][1]['position']], $case);
        }
        $this->assertSame('Step one failed: a statement was refused.', $rows[$names['failed']]['steps'][0]['error']);
        $this->assertSame(1, $rows[$names['failed']]['steps'][0]['attempts']);
        $this->assertNotNull($rows[$names['failed']]['steps'][0]['endedAt']);
        $this->assertContains($names['running'], (array) $status->json('database.stepsRunning'));
        $this->assertSame([$names['failed'], $names['interrupted']], array_values(array_intersect((array) $status->json('database.stepsFailed'), $names)));
        $this->assertSame([$names['waiting']], array_values(array_intersect((array) $status->json('database.stepsWaiting'), $names)));
        $this->assertNotContains($names['succeeded'], [...(array) $status->json('database.stepsRunning'), ...(array) $status->json('database.stepsFailed'), ...(array) $status->json('database.stepsWaiting')]);
        $this->assertSame([$names['interrupted'], $names['failed']], array_values(array_intersect(array_column((array) $failed->json('items'), 'name'), $names)));
    }

    public function test_a_second_page_under_a_filter_on_the_steps_follows_the_first(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $store = $this->app->make(DeferredStepStore::class);
        $names = [];
        foreach (['c', 'b', 'a'] as $case) {
            $name = $this->appliedWithoutItsFile('800000', $case, 1);
            $store->record($name, [DeferredStep::sql('Step of '.$case, 'SELECT 1')]);
            $store->markRunning($name, DeferredStepType::Step, 1);
            $store->markEnded($name, DeferredStepType::Step, 1, 'The step was refused.');
            $names[] = $name;
        }
        rsort($names, SORT_STRING);

        $first = $this->callOperation('GET', '/api/v1/migrations?stepsState=failed&limit=2', headers: $as);
        $second = $this->callOperation('GET', '/api/v1/migrations?stepsState=failed&limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as);

        $this->assertSame(array_slice($names, 0, 2), array_column((array) $first->json('items'), 'name'));
        $this->assertSame($names[2], $second->json('items.0.name'));
        $this->assertSame(['failed'], array_values(array_unique(array_column([...(array) $first->json('items'), ...(array) $second->json('items')], 'stepsState'))));
    }

    public function test_steps_of_a_migration_neither_applied_nor_in_the_code_are_left_out_as_the_list_leaves_it_out(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $name = '9999_12_31_300000_gone_'.strtolower($this->ids->next()->value);
        $this->app->make(DeferredStepStore::class)->record($name, [DeferredStep::sql('Step of a gone migration', 'SELECT 1')]);

        $status = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $list = $this->callOperation('GET', '/api/v1/migrations?stepsState=waiting&limit=200', headers: $as);

        $this->assertNotContains($name, [...(array) $status->json('database.stepsRunning'), ...(array) $status->json('database.stepsFailed'), ...(array) $status->json('database.stepsWaiting')]);
        $this->assertNotContains($name, array_column((array) $list->json('items'), 'name'));
    }

    public function test_each_applied_migration_answers_when_it_applied_and_null_where_that_was_not_recorded(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $recorded = $this->appliedWithoutItsFile('600000', 'recorded', 1);
        $before = $this->appliedWithoutItsFile('600000', 'before', 1);
        $at = CarbonImmutable::now('UTC')->startOfSecond()->subHour();
        DB::table('migrations')->where('migration', $recorded)->update(['applied_at' => $at->format('Y-m-d H:i:sP')]);

        $list = $this->callOperation('GET', '/api/v1/migrations?state=applied&limit=200', headers: $as);

        $this->assertRespondsAsDeclared($list);
        $rows = array_column((array) $list->json('items'), 'appliedAt', 'name');
        $this->assertSame($at->format('Y-m-d\TH:i:s\Z'), $rows[$recorded] ?? 'missing');
        $this->assertArrayHasKey($before, $rows);
        $this->assertNull($rows[$before]);
    }

    public function test_the_migrations_are_listed_newest_first_by_name_and_a_second_page_follows_the_first(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        foreach (['a', 'b', 'c', 'd'] as $case) {
            $this->appliedWithoutItsFile('500000', $case, 1);
        }
        $expected = DB::table('migrations')->orderByDesc('migration')->limit(6)->pluck('migration')->all();

        $first = $this->callOperation('GET', '/api/v1/migrations?limit=3', headers: $as);
        $second = $this->callOperation('GET', '/api/v1/migrations?limit=3&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as);

        $this->assertSame(array_slice($expected, 0, 3), array_column((array) $first->json('items'), 'name'));
        $this->assertSame(array_slice($expected, 3, 3), array_column((array) $second->json('items'), 'name'));
        $this->assertIsString($second->json('nextCursor'));
    }

    public function test_a_page_of_migrations_is_read_in_the_same_statements_whatever_its_size(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $store = $this->app->make(DeferredStepStore::class);
        for ($index = 0; $index < 12; $index++) {
            $name = $this->appliedWithoutItsFile('999999', sprintf('%02d', $index), 1);
            $store->record($name, [DeferredStep::sql('Step of '.$index, 'SELECT 1')]);
            if ($index < 10) {
                foreach ([[DeferredStepType::Step, 1], [DeferredStepType::Cleanup, 0]] as [$type, $position]) {
                    $store->markRunning($name, $type, $position);
                    $store->markEnded($name, $type, $position, null);
                }
            }
        }
        // The two newest wait, so each page asks the lock of those two and of no other.
        $this->callOperation('GET', '/api/v1/migrations?limit=2', headers: $as);

        $small = $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', '/api/v1/migrations?limit=2', headers: $as)->assertStatus(200));
        $large = $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', '/api/v1/migrations?limit=12', headers: $as)->assertStatus(200));

        $this->assertGreaterThan(0, $small);
        $this->assertSame($small, $large);
    }

    public function test_a_disk_that_cannot_be_measured_is_answered_as_unknown(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $this->disk->freeBytes = null;

        $status = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);

        $this->assertNull($status->json('database.freeDiskBytes'));
        $this->assertSame($this->app->make(DiskGuard::class)->marginBytes(), $status->json('database.diskMarginBytes'));
        $this->assertStringNotContainsString('fake disk', (string) $status->getContent());
    }

    public function test_the_scheduler_is_stopped_once_it_has_started_no_run_for_longer_than_the_health_address_allows(): void
    {
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $this->afterEverything();
        $this->tick();
        $ticked = CarbonImmutable::now();

        $running = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $this->travel(SystemSettings::DEFAULT_HEALTH_SCHEDULER_QUIET_SECONDS + 60)->seconds();
        $stopped = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $health = $this->callOperation('GET', '/api/v1/health');

        $this->assertFalse($running->json('scheduler.stopped'));
        $this->assertTrue($stopped->json('scheduler.stopped'));
        $this->assertSame($ticked->getTimestamp(), CarbonImmutable::parse((string) $stopped->json('scheduler.lastRunStartedAt'))->getTimestamp());
        $this->assertEquals(['status' => 'failing'], self::withoutTags($health->json()));
    }

    public function test_the_job_queue_is_stuck_once_a_job_has_waited_untaken_for_longer_than_the_health_address_allows(): void
    {
        AuditTestTables::ensure();
        [, $as] = $this->person([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $this->beforeEverything();
        $queue = 'status-'.$this->ids->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('waiting-'.$queue))->onQueue($queue)));
        $pushedAt = CarbonImmutable::now();
        $this->tick();

        $waiting = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $this->travel(SystemSettings::DEFAULT_HEALTH_WORKER_WAIT_SECONDS + 60)->seconds();
        $this->tick();
        $stuck = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $health = $this->callOperation('GET', '/api/v1/health');

        $this->assertFalse($waiting->json('jobQueue.stuck'));
        $this->assertTrue($stuck->json('jobQueue.stuck'));
        $this->assertGreaterThan(0, $stuck->json('jobQueue.waitingCount'), 'A stuck job queue is never shown with nothing waiting.');
        $this->assertFalse($stuck->json('scheduler.stopped'));
        $this->assertSame($pushedAt->getTimestamp(), CarbonImmutable::parse((string) $stuck->json('jobQueue.oldestWaitingSince'))->getTimestamp());
        $this->assertEquals(['status' => 'failing'], self::withoutTags($health->json()));
    }

    /**
     * Record a migration as applied in an upgrade, as an upgrade by code that no longer holds its file
     * would have left it, under a name no real migration has and that sorts after every real one.
     *
     * @param  string  $group  The digits after the date, which order one test's migrations against another's.
     * @param  string  $case  What it stands for, in its name.
     * @param  int  $upgrade  The upgrade's number.
     * @return string The migration's name.
     */
    private function appliedWithoutItsFile(string $group, string $case, int $upgrade): string
    {
        $name = '9999_12_31_'.$group.'_'.$case.'_'.strtolower($this->ids->next()->value);
        DB::table('migrations')->insert(['migration' => $name, 'batch' => $upgrade]);

        return $name;
    }

    /**
     * How many statements some work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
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
        $runs->finish($runs->start('systemStatusTest.tick'), null);
    }
}
