<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Console\Commands\Db\DatabaseCommand;
use App\Contracts\DatabaseHostDisk;
use App\Contracts\DeferredStepScheduler;
use App\Enums\DeferredRunOutcome;
use App\Enums\DeferredStepType;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DeferredStepRunner;
use App\Services\Database\DeferredStepStore;
use App\Services\Database\MigrationCatalogue;
use App\Support\Audit\RecordWriteRefused;
use App\Support\Database\DeferredStep;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\FakeDatabaseHostDisk;
use Tests\Support\MemoryLogger;
use Tests\Support\RecordingStepScheduler;
use Tests\TestCase;

/**
 * Deferred migration steps through the real commands against the run's own database: recorded when the
 * migration applies, run in order, refused by the disk guard and run again once there is room, the
 * cleanup held back until every step has succeeded, harmless when run again, and run by one process at
 * a time. Each case applies a migration of its own from `migrations/`, which exists only for the tests.
 */
final class DeferredStepsTest extends TestCase
{
    /** The fake disk every case but the race reads, with room to spare until a case says otherwise. */
    private FakeDatabaseHostDisk $disk;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = new FakeDatabaseHostDisk(100 * 1073741824);
        $this->app->instance(DatabaseHostDisk::class, $this->disk);
    }

    public function test_an_upgrade_records_the_steps_and_runs_them_in_order_then_the_cleanup(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('inOrder')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame([1, 2, 3, 0], array_map(intval(...), DB::table('deferred_in_order')->orderBy('id')->pluck('position')->all()));
        $this->assertSame(
            [['step', 1, 'succeeded', 1], ['step', 2, 'succeeded', 1], ['step', 3, 'succeeded', 1], ['cleanup', 0, 'succeeded', 1]],
            $this->states('0002_01_01_000001_deferred_in_order'),
        );
        $this->assertStringContainsString('Step 2 of 0002_01_01_000001_deferred_in_order (Write 2) succeeded.', $output);
        $this->assertFalse($this->app->make(MigrationWindow::class)->isOpen(), 'An upgrade leaves the write guard open.');

        [, $status] = $this->runCommand('mh:db:status', ['--path' => [$this->folder('inOrder')]]);
        $this->assertStringContainsString('0002_01_01_000001_deferred_in_order', $status);
        $this->assertStringContainsString('Write 3', $status);
        $this->assertStringContainsString('free on the fake disk', $status);
    }

    public function test_a_refused_step_shows_its_migration_as_failed_and_runs_again_once_there_is_room(): void
    {
        $migration = '0002_01_01_000002_deferred_refused';
        // 6 GB free less the 5 GB margin leaves 1 GB, and the second step needs 2 GB.
        $this->disk->freeBytes = 6 * 1073741824;

        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('refused')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Refused', $output);
        $this->assertSame(0, DB::table('deferred_refused')->count(), 'A refusal runs no step at all.');
        $this->assertSame([['step', 1, 'failed', 0], ['step', 2, 'failed', 0], ['cleanup', 0, 'waiting', 0]], $this->states($migration));
        $error = DB::table('migration_steps')->where(['migration' => $migration, 'position' => 2])->value('error');
        $this->assertIsString($error);
        $this->assertStringContainsString('needs 2 GB', $error);
        [, $status] = $this->runCommand('mh:db:status', ['--path' => [$this->folder('refused')]]);
        $this->assertStringContainsString('failed', $status);

        $this->disk->freeBytes = null;
        $this->runCommand('mh:db:redefer', ['name' => 'deferred_refused', '--path' => [$this->folder('refused')]]);
        $this->assertSame(0, DB::table('deferred_refused')->count(), 'A disk that cannot be measured refuses too.');

        $this->disk->freeBytes = 8 * 1073741824;
        [$exitCode, $output] = $this->runCommand('mh:db:redefer', ['name' => 'deferred_refused', '--path' => [$this->folder('refused')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(2, DB::table('deferred_refused')->count());
        $this->assertSame([['step', 1, 'succeeded', 1], ['step', 2, 'succeeded', 1], ['cleanup', 0, 'succeeded', 1]], $this->states($migration));
    }

    public function test_the_cleanup_waits_until_every_step_has_succeeded(): void
    {
        $migration = '0002_01_01_000003_deferred_cleanup_waits';

        $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('cleanupWaits')]]);

        $this->assertSame(['step 1'], DB::table('deferred_cleanup_waits')->orderBy('marker')->pluck('marker')->all());
        $this->assertSame([['step', 1, 'succeeded', 1], ['step', 2, 'failed', 1], ['step', 3, 'waiting', 0], ['cleanup', 0, 'waiting', 0]], $this->states($migration));
        $this->assertSame('The gate is shut.', DB::table('migration_steps')->where(['migration' => $migration, 'position' => 2])->value('error'));

        // The gate stands for the migration's own state, so it is opened as the migration's work.
        $this->app->make(MigrationWindow::class)->during(fn (): bool => DB::table('deferred_cleanup_gate')->insert(['opened' => true]));
        [$exitCode, $output] = $this->runCommand('mh:db:run-deferred', ['name' => 'cleanup_waits', '--path' => [$this->folder('cleanupWaits')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(['cleanup', 'step 1', 'step 2', 'step 3'], DB::table('deferred_cleanup_waits')->orderBy('marker')->pluck('marker')->all());
        $this->assertSame([['step', 1, 'succeeded', 2], ['step', 2, 'succeeded', 2], ['step', 3, 'succeeded', 1], ['cleanup', 0, 'succeeded', 1]], $this->states($migration));
    }

    public function test_a_step_run_a_second_time_does_no_harm(): void
    {
        $migration = '0002_01_01_000004_deferred_run_twice';
        $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('runTwice')]]);
        $first = DB::table('deferred_run_twice')->orderBy('id')->get()->all();

        [$exitCode, $output] = $this->runCommand('mh:db:run-deferred', ['name' => $migration, '--path' => [$this->folder('runTwice')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('The disk guard is waived', $output);
        $this->assertEquals($first, DB::table('deferred_run_twice')->orderBy('id')->get()->all());
        $this->assertSame(0, DB::table('deferred_run_twice')->whereNull('doubled')->count());
        $this->assertSame(500, (int) DB::table('deferred_run_twice')->max('doubled'));
        $this->assertSame([['step', 1, 'succeeded', 2], ['step', 2, 'succeeded', 2], ['cleanup', 0, 'succeeded', 2]], $this->states($migration));
    }

    public function test_steps_whose_lock_another_process_holds_are_not_run(): void
    {
        $migration = '0002_01_01_000005_deferred_busy';
        $other = $this->otherConnection();
        $hold = $other->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))');
        $hold->execute([DeferredStepRunner::lockName($migration)]);

        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('busy')]]);
        [$runExitCode, $runOutput] = $this->runCommand('mh:db:run-deferred', ['name' => $migration, '--path' => [$this->folder('busy')]]);
        [, $status] = $this->runCommand('mh:db:status', ['--path' => [$this->folder('busy')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Another process is running the deferred steps', $output);
        $this->assertSame(1, $runExitCode, $runOutput);
        $this->assertSame(0, DB::table('deferred_busy')->count());
        $this->assertStringContainsString($migration.' (running now)', $status);

        $other->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([DeferredStepRunner::lockName($migration)]);
        $this->runCommand('mh:db:redefer', ['name' => $migration, '--path' => [$this->folder('busy')]]);
        $this->assertSame(1, DB::table('deferred_busy')->count());
    }

    public function test_two_upgrades_started_at_the_same_moment_run_each_step_once_between_them(): void
    {
        // Both are held at the upgrade lock until each has said it is waiting, so they truly meet there.
        $holder = $this->otherConnection();
        $holder->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([DatabaseCommand::UPGRADE_LOCK]);
        $command = [PHP_BINARY, base_path('artisan'), 'mh:db:upgrade', '--path='.$this->folder('race'), '--no-interaction'];
        $processes = [];
        foreach ([1, 2] as $copy) {
            $pipes = [];
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[$copy] = [$process, $pipes];
        }
        /** @var array<int, string> $outputs What each upgrade printed. */
        $outputs = [];
        foreach ($processes as $copy => [, $pipes]) {
            $said = '';
            while (! str_contains($said, 'waiting for it to finish') && ($line = fgets($pipes[1])) !== false) {
                $said .= $line;
            }
            $this->assertStringContainsString('waiting for it to finish', $said, "Upgrade {$copy} never waited for the lock.");
            $outputs[$copy] = $said;
        }
        $holder->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([DatabaseCommand::UPGRADE_LOCK]);
        foreach ($processes as $copy => [$process, $pipes]) {
            $outputs[$copy] = ($outputs[$copy] ?? '').stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), (string) $outputs[$copy]);
        }

        $this->assertSame(
            ['0' => 1, '1' => 1, '2' => 1],
            ApiTestCase::withoutTags(DB::table('deferred_race')->groupBy('position')->orderBy('position')->selectRaw('position, count(*) AS runs')->pluck('runs', 'position')
                ->map(intval(...))->all()),
        );
        $this->assertSame(1, DB::table('deferred_race')->distinct()->count('process'), 'One process ran every step.');
        $this->assertSame(1, DB::table('migrations')->where('migration', '0002_01_01_000006_deferred_race')->count());
    }

    public function test_a_migration_that_fails_still_has_the_steps_of_those_before_it_run_and_fails_the_upgrade(): void
    {
        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('stopsPartWay')]]);

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('The upgrade stopped at the last migration that applied: This migration fails part way.', $output);
        $this->assertSame([['step', 1, 'succeeded', 1], ['step', 2, 'succeeded', 1], ['cleanup', 0, 'succeeded', 1]], $this->states('0002_01_01_000007_deferred_before_failure'));
        $this->assertSame(2, DB::table('deferred_before_failure')->count());
        $this->assertContains('0002_01_01_000008_fails_in_up', $this->app->make(MigrationCatalogue::class)->pending());
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('fails_in_up'));
        $this->assertFalse($this->app->make(MigrationWindow::class)->isOpen(), 'A failed upgrade leaves the write guard open.');
        $this->expectException(RecordWriteRefused::class);
        DB::update('UPDATE deferred_before_failure SET position = position');
    }

    public function test_a_failing_cleanup_is_recorded_logged_and_run_again_and_halts_nothing(): void
    {
        $migration = '0002_01_01_000009_deferred_cleanup_fails';
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        [$exitCode, $output] = $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('cleanupFails')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString("The cleanup of {$migration} failed, and is run again with the steps: The cleanup gate is shut.", $output);
        $this->assertSame([['step', 1, 'succeeded', 1], ['step', 2, 'succeeded', 1], ['cleanup', 0, 'failed', 1]], $this->states($migration));
        $this->assertSame('The cleanup gate is shut.', DB::table('migration_steps')->where(['migration' => $migration, 'type' => 'cleanup'])->value('error'));
        $this->assertSame(['A migration cleanup failed'], $log->messages('error'));

        $this->app->make(DeferredStepScheduler::class)->schedule($migration);
        $this->assertSame([['step', 1, 'succeeded', 1], ['step', 2, 'succeeded', 1], ['cleanup', 0, 'failed', 2]], $this->states($migration));

        $this->app->make(MigrationWindow::class)->during(fn (): bool => DB::table('deferred_cleanup_fails_gate')->insert(['opened' => true]));
        [$exitCode, $output] = $this->runCommand('mh:db:redefer', ['name' => $migration, '--path' => [$this->folder('cleanupFails')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame([['step', 1, 'succeeded', 2], ['step', 2, 'succeeded', 2], ['cleanup', 0, 'succeeded', 3]], $this->states($migration));
    }

    public function test_asking_for_every_step_again_while_another_process_runs_them_changes_nothing(): void
    {
        $migration = '0002_01_01_000014_deferred_held';
        $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('heldWhileReset')]]);
        $done = [['step', 1, 'succeeded', 1], ['step', 2, 'succeeded', 1], ['cleanup', 0, 'succeeded', 1]];
        $this->assertSame($done, $this->states($migration));
        $other = $this->otherConnection();
        $other->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([DeferredStepRunner::lockName($migration)]);

        [, $redefer] = $this->runCommand('mh:db:redefer', ['name' => $migration, '--path' => [$this->folder('heldWhileReset')]]);
        [$runExitCode, $run] = $this->runCommand('mh:db:run-deferred', ['name' => $migration, '--path' => [$this->folder('heldWhileReset')]]);

        $this->assertStringContainsString('Another process is running the deferred steps', $redefer);
        $this->assertSame(1, $runExitCode, $run);
        $this->assertStringContainsString('Another process is running the deferred steps', $run);
        $this->assertSame($done, $this->states($migration));
    }

    public function test_a_chunked_step_runs_until_a_chunk_changes_nothing_and_an_sql_step_is_one_statement(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        $connection = DB::connection();
        $window->during(static fn (): bool => DB::unprepared('CREATE TEMPORARY TABLE chunked_rows (id integer PRIMARY KEY, done boolean NOT NULL); INSERT INTO chunked_rows SELECT n, false FROM generate_series(1, 5) AS n'));
        $chunked = DeferredStep::chunkedSql('Mark two at a time', 'UPDATE chunked_rows SET done = true WHERE id IN (SELECT id FROM chunked_rows WHERE NOT done ORDER BY id LIMIT 2)');

        $chunks = $window->during(static fn (): int => $chunked->perform($connection));

        $this->assertSame(4, $chunks, 'Two, two, one, then the chunk that changed nothing.');
        $this->assertSame(0, DB::table('chunked_rows')->where('done', false)->count());
        $this->expectException(QueryException::class);
        $window->during(static fn (): int => DeferredStep::sql('Two statements', 'UPDATE chunked_rows SET done = false; UPDATE chunked_rows SET done = true')->perform($connection));
    }

    public function test_a_run_inside_a_transaction_is_refused(): void
    {
        DB::beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            $this->app->make(DeferredStepRunner::class)->run('0002_01_01_000001_deferred_in_order', false);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_step_that_leaves_a_transaction_open_fails_and_the_transaction_is_rolled_back(): void
    {
        $migration = '0002_01_01_000011_deferred_leaves_transaction';

        $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('leavesTransaction')]]);

        $this->assertSame([['step', 1, 'failed', 1], ['cleanup', 0, 'waiting', 0]], $this->states($migration));
        $error = DB::table('migration_steps')->where(['migration' => $migration, 'position' => 1])->value('error');
        $this->assertIsString($error);
        $this->assertStringContainsString('it left a transaction open, which was rolled back', $error);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('deferred_leaves_transaction')->count());
    }

    public function test_a_migration_whose_steps_differ_from_those_recorded_is_not_run(): void
    {
        $migration = '0002_01_01_000010_deferred_count_changed';
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('countChanged/recorded')]]);
        $recorded = $this->states($migration);

        [$exitCode, $output] = $this->runCommand('mh:db:redefer', ['name' => $migration, '--path' => [$this->folder('countChanged/changed')]]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('lists 3 deferred steps and 2 were recorded: an applied migration was changed. Nothing was run.', $output);
        $this->assertSame([['step', 1, 'waiting', 1], ['step', 2, 'waiting', 1], ['cleanup', 0, 'waiting', 1]], $this->states($migration));
        $this->assertSame([['step', 1, 'succeeded', 1], ['step', 2, 'succeeded', 1], ['cleanup', 0, 'succeeded', 1]], $recorded);
        $this->assertTrue($log->has('error', 'Deferred steps not run: the migration differs from what was recorded'));
    }

    public function test_a_step_left_running_by_a_process_that_died_shows_as_interrupted_and_runs_again(): void
    {
        $migration = '0002_01_01_000012_deferred_interrupted';
        $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('interrupted')]]);
        $this->app->make(DeferredStepStore::class)->markRunning($migration, DeferredStepType::Step, 1);

        [, $status] = $this->runCommand('mh:db:status', ['--path' => [$this->folder('interrupted')]]);
        $run = $this->app->make(DeferredStepRunner::class)->run($migration, false);

        $this->assertMatchesRegularExpression('/\|\s*1\s*\|\s*Count 1\s*\|\s*interrupted\s*\|/', $status);
        $this->assertSame(DeferredRunOutcome::Finished, $run->outcome);
        $this->assertSame([['step', 1, 'succeeded', 3], ['cleanup', 0, 'succeeded', 2]], $this->states($migration));
        $this->assertSame(2, DB::table('deferred_interrupted')->count());
    }

    public function test_a_run_that_loses_its_session_stops_with_the_step_left_running_and_never_goes_on_unlocked(): void
    {
        $migration = '0002_01_01_000013_deferred_lose_session';
        $this->app->instance(DeferredStepScheduler::class, new RecordingStepScheduler);
        $this->runCommand('mh:db:upgrade', ['--path' => [$this->folder('loseSession')]]);

        try {
            $this->app->make(DeferredStepRunner::class)->run($migration, false);
            $this->fail('The run carried on after its session was lost.');
        } catch (LostConnectionException $lost) {
            $this->assertStringContainsString('session was lost', $lost->getMessage());
        }

        $this->assertSame(0, DB::table('deferred_lose_session')->count(), 'The step\'s write was sent again in a new session.');
        $this->assertSame([['step', 1, 'running', 1], ['cleanup', 0, 'waiting', 0]], $this->states($migration));
        [, $status] = $this->runCommand('mh:db:status', ['--path' => [$this->folder('loseSession')]]);
        $this->assertStringContainsString('interrupted', $status);
    }

    /**
     * The folder of one case's migrations.
     *
     * @param  string  $case  The folder's name under `migrations/`.
     */
    private function folder(string $case): string
    {
        return __DIR__.'/migrations/'.$case;
    }

    /**
     * Each row of a migration's steps as type, position, state and attempts, steps first.
     *
     * @param  string  $migration  The migration's name.
     * @return list<array{0: string, 1: int, 2: string, 3: int}>
     */
    private function states(string $migration): array
    {
        $rows = [];
        foreach (DB::table('migration_steps')->where('migration', $migration)->orderByRaw("type = 'cleanup'")->orderBy('position')->get() as $row) {
            /** @var object{type: string, position: int, state: string, attempts: int} $row */
            $rows[] = [$row->type, (int) $row->position, $row->state, (int) $row->attempts];
        }

        return $rows;
    }

    /**
     * A second connection to the run's database, as another process would have.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
