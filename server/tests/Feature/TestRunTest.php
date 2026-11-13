<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\TestRun;

/**
 * A Feature test runs in a world of its own: the run's database, migrated, and the run's temp directory.
 * And a run's world goes when it ends: a run that ends removes its own, a run that was killed has its
 * own removed by the next run to start, a live run's is left alone, and a kept run's stays.
 *
 * The runs whose ends are watched are child processes, each a TestRun started in a folder inside this
 * run's temp directory, with its published log there too, so nothing they do reaches this run's world
 * or the checkout; the kept run's directory goes with this run's, and its database is dropped here.
 */
final class TestRunTest extends TestCase
{
    /** What the last run to end wrote to its standard error. */
    private string $runErrors = '';

    public function test_the_database_is_the_runs_own_and_migrated(): void
    {
        $run = TestRun::current();

        $this->assertSame($run->name, DB::connection()->getDatabaseName());
        $this->assertSame($run->name, DB::scalar('SELECT current_database()'));
        $this->assertTrue(Schema::hasTable('migrations'));
        $this->assertMatchesRegularExpression('/^mh_test(run|keep)_[0-9a-f]{12}$/', $run->name);
    }

    public function test_the_temp_directory_and_storage_are_the_runs_own(): void
    {
        $run = TestRun::current();

        $this->assertSame($run->temporaryDirectory, rtrim(sys_get_temp_dir(), '/'));
        $this->assertSame($run->temporaryDirectory.'/storage', storage_path());
        $this->assertFileExists($run->temporaryDirectory.'/run.lock');
    }

    public function test_a_second_test_finds_the_database_already_made_and_migrated(): void
    {
        $this->assertFalse(TestRun::current()->prepareDatabase());
        $this->assertFalse(TestRun::current()->claimMigration());
        $this->assertGreaterThan(0, DB::table('migrations')->count());
    }

    public function test_a_run_that_ends_removes_its_world_a_killed_ones_is_reaped_and_a_live_or_kept_one_is_left(): void
    {
        $base = TestRun::current()->temporaryDirectory.'/runs-'.bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($base, 0700));
        $server = $this->serverConnection();

        $ended = $this->startRun($base);
        $this->assertSame(0, $this->endRun($ended));
        $this->assertWorldGone($server, $base, $ended['name'], 'A run that ended');

        $alive = $this->startRun($base);
        $kept = $this->startRun($base, keep: true);
        // Whatever this test finds, the live run is ended and the kept run's database dropped.
        $this->beforeApplicationDestroyed(function () use ($alive, $kept, $server): void {
            if (is_resource($alive['input'])) {
                $this->endRun($alive);
            }
            $server->exec('DROP DATABASE IF EXISTS "'.$kept['name'].'" WITH (FORCE)');
        });
        $this->assertSame(0, $this->endRun($kept), $this->runErrors);
        $this->assertStringStartsWith(TestRun::KEEP_PREFIX, $kept['name']);
        $killed = $this->startRun($base);
        $this->assertTrue(proc_terminate($killed['process'], 9));
        proc_close($killed['process']);
        $this->assertWorldThere($server, $base, $killed['name'], 'A killed run before the next one starts');

        // The killed run's database session goes a moment after the process; waiting for its lock is
        // waiting for that, so the next run finds it dead.
        $server->exec("SET lock_timeout = '20s'");
        $server->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$killed['name']]);
        $server->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$killed['name']]);
        $reaper = $this->startRun($base);
        $this->assertSame(0, $this->endRun($reaper), $this->runErrors);

        $this->assertWorldGone($server, $base, $killed['name'], 'A killed run after the next one started');
        $this->assertWorldGone($server, $base, $reaper['name'], 'The reaping run once it ended');
        $this->assertWorldThere($server, $base, $alive['name'], 'A live run');
        $this->assertWorldThere($server, $base, $kept['name'], 'A kept run');
        $this->assertFileExists($base.'/published.log');

        $this->assertSame(0, $this->endRun($alive));
        $this->assertWorldGone($server, $base, $alive['name'], 'The live run once it ended');
    }

    /**
     * Start a run in a process of its own and wait until it has its world: its directory and its
     * database. It then waits for its standard input to close.
     *
     * @param  string  $base  The folder its directory is made in.
     * @param  bool  $keep  Whether it is started with MH_TEST_KEEP.
     * @return array{name: string, process: resource, input: resource, errors: resource}
     */
    private function startRun(string $base, bool $keep = false): array
    {
        $code = 'require '.var_export(base_path('tests/TestRun.php'), true).'; '
            .'$run = \\Tests\\TestRun::start('.var_export($base.'/published.log', true).'); '
            .'$run->prepareDatabase(); '
            .'fwrite(STDOUT, $run->name."\\n"); fflush(STDOUT); '
            .'stream_get_contents(STDIN);';
        $environment = getenv();
        $environment['TMPDIR'] = $base;
        $environment['MH_TEST_KEEP'] = $keep ? '1' : '';
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
        $this->assertIsResource($process);
        $name = trim((string) fgets($pipes[1]));
        $this->assertMatchesRegularExpression('/^mh_test(run|keep)_[0-9a-f]{12}$/', $name, 'The run did not start.');

        return ['name' => $name, 'process' => $process, 'input' => $pipes[0], 'errors' => $pipes[2]];
    }

    /**
     * Let a run end as a run does when its suite is done, and wait for it.
     *
     * @param  array{name: string, process: resource, input: resource, errors: resource}  $run  The run.
     * @return int Its exit code.
     */
    private function endRun(array $run): int
    {
        fclose($run['input']);
        $this->runErrors = (string) stream_get_contents($run['errors']);

        return proc_close($run['process']);
    }

    /**
     * Assert that a run's directory and database are gone.
     *
     * @param  \PDO  $server  A connection to the database server.
     * @param  string  $base  The folder of the run's directory.
     * @param  string  $name  The run's name.
     * @param  string  $which  Which run, for the failure message.
     */
    private function assertWorldGone(\PDO $server, string $base, string $name, string $which): void
    {
        $this->assertDirectoryDoesNotExist($base.'/'.$name, "{$which} left its directory.");
        $this->assertFalse($this->databaseExists($server, $name), "{$which} left its database.");
    }

    /**
     * Assert that a run's directory and database are there.
     *
     * @param  \PDO  $server  A connection to the database server.
     * @param  string  $base  The folder of the run's directory.
     * @param  string  $name  The run's name.
     * @param  string  $which  Which run, for the failure message.
     */
    private function assertWorldThere(\PDO $server, string $base, string $name, string $which): void
    {
        $this->assertDirectoryExists($base.'/'.$name, "{$which} lost its directory.");
        $this->assertTrue($this->databaseExists($server, $name), "{$which} lost its database.");
    }

    /**
     * Whether a database of that name is on the server.
     *
     * @param  \PDO  $server  A connection to the database server.
     * @param  string  $name  The database's name.
     */
    private function databaseExists(\PDO $server, string $name): bool
    {
        $found = $server->prepare('SELECT count(*) FROM pg_database WHERE datname = ?');
        $found->execute([$name]);

        return (int) $found->fetchColumn() === 1;
    }

    /**
     * A connection to the database server itself, as a run's own lock connection is made.
     */
    private function serverConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
