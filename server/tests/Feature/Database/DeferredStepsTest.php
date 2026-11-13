<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\DatabaseHostDisk;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\DeferredStepRunner;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeDatabaseHostDisk;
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
        $command = [PHP_BINARY, base_path('artisan'), 'mh:db:upgrade', '--path='.$this->folder('race'), '--no-interaction'];
        $processes = [];
        foreach ([1, 2] as $copy) {
            $pipes = [];
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[$copy] = [$process, $pipes];
        }
        $outputs = [];
        foreach ($processes as $copy => [$process, $pipes]) {
            $outputs[$copy] = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), (string) $outputs[$copy]);
        }

        $this->assertSame(
            ['0' => 1, '1' => 1, '2' => 1],
            DB::table('deferred_race')->groupBy('position')->orderBy('position')->selectRaw('position, count(*) AS runs')->pluck('runs', 'position')
                ->map(intval(...))->all(),
        );
        $this->assertSame(1, DB::table('deferred_race')->distinct()->count('process'), 'One process ran every step.');
        $this->assertSame(1, DB::table('migrations')->where('migration', '0002_01_01_000006_deferred_race')->count());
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
     * Each row of a migration's steps as kind, position, state and attempts, steps first.
     *
     * @param  string  $migration  The migration's name.
     * @return list<array{0: string, 1: int, 2: string, 3: int}>
     */
    private function states(string $migration): array
    {
        $rows = [];
        foreach (DB::table('migration_steps')->where('migration', $migration)->orderByRaw("kind = 'cleanup'")->orderBy('position')->get() as $row) {
            /** @var object{kind: string, position: int, state: string, attempts: int} $row */
            $rows[] = [$row->kind, (int) $row->position, $row->state, (int) $row->attempts];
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
