<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use Illuminate\Support\Facades\DB;
use Tests\TestRun;

/**
 * Runs a test's work against a database of its own, so that what the work commits (a command run through
 * artisan, the samples loaded, a record whose audit entry is written only when its transaction commits)
 * never reaches the run's database, which every later test of the run shares.
 */
trait DatabaseOfItsOwn
{
    /**
     * Run the work against a database made for it on the database server and dropped afterwards, also when
     * the work fails.
     *
     * The database takes the run's name and a suffix of the test's own, so no other run or test makes or
     * reuses it, and CREATE refuses one that is already there.
     *
     * @param  string  $suffix  What sets this test's database apart from the others of the run.
     * @param  bool  $installed  Whether the database is installed with `mh db install` before the work.
     * @param  callable(): void  $work  The test's commands and assertions.
     */
    private function inDatabaseOfItsOwn(string $suffix, bool $installed, callable $work): void
    {
        $scratch = TestRun::current()->name.$suffix;
        $guard = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $guard->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);
            if ($installed) {
                [$installExitCode, $installOutput] = $this->runCommand('mh:db:install');
                $this->assertSame(0, $installExitCode, $installOutput);
            }

            $work();
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $guard->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    /**
     * A connection to the database server holding the lock of a database's name, so that another run's
     * reaper, which drops a database of a run's name whose lock is free, leaves it alone; the test drops
     * the database itself when done.
     *
     * @param  string  $name  The database's name.
     */
    private function lockedServerConnection(string $name): \PDO
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $connection->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);

        return $connection;
    }
}
