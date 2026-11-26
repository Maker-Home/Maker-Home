<?php

declare(strict_types=1);

namespace Tests\Support\Purchases;

/**
 * A process of its own that makes a placing a deadlock's victim: it takes the second of two locks in a
 * transaction, says `ready` on a line of its own, waits until another session of the run's database waits
 * on that second lock, so holds the first, and then asks for the first. Each waiting session looks for a
 * deadlock once, when its own `deadlock_timeout` has passed, and the one that finds it is ended. This one
 * asks a moment after the placing began to wait, so with the same timeout the two would look at nearly the
 * same moment and either could be ended; it sets its own timeout far longer, so the placing's look comes
 * first and the placing is the one ended. It then holds both, commits and says `done`.
 * Started as `php -r` with the run's environment; it boots nothing of the application.
 */
final class ConcurrentLockHolder
{
    /** How long it waits for the other session to wait, in seconds. */
    private const int WAIT_SECONDS = 30;

    /** This session's own wait before it looks for a deadlock: far past the placing's, so the placing's look comes first. */
    private const string OWN_DEADLOCK_TIMEOUT = '20s';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $database  The run's database.
     * @param  string  $first  The lock the placing takes first.
     * @param  string  $second  The lock the placing takes second, which this holds first.
     */
    public static function command(string $database, string $first, string $second): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$database, $first, $second])).');';
    }

    /**
     * Hold the second lock, wait for the placing to wait on it, and ask for the first.
     *
     * @param  string  $database  The run's database.
     * @param  string  $first  The lock the placing takes first.
     * @param  string  $second  The lock the placing takes second.
     *
     * @throws \RuntimeException When no other session waited within the time.
     */
    public static function run(string $database, string $first, string $second): void
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.$database,
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $connection->beginTransaction();
        $connection->exec('SET LOCAL deadlock_timeout = \''.self::OWN_DEADLOCK_TIMEOUT.'\'');
        $connection->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([$second]);
        fwrite(STDOUT, "ready\n");
        // A 64-bit key is kept in pg_locks as its high half in classid and its low half in objid.
        $waiting = $connection->prepare(
            'SELECT count(*) FROM pg_locks, (SELECT hashtextextended(?, 0) AS lock_key) AS wanted
            WHERE locktype = \'advisory\' AND NOT granted AND objsubid = 1 AND pid <> pg_backend_pid()
                AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
                AND classid = ((wanted.lock_key >> 32) & 4294967295)::oid
                AND objid = (wanted.lock_key & 4294967295)::oid',
        );
        $until = microtime(true) + self::WAIT_SECONDS;
        do {
            $waiting->execute([$second]);
            if ((int) $waiting->fetchColumn() > 0) {
                $connection->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([$first]);
                $connection->commit();
                fwrite(STDOUT, "done\n");

                return;
            }
        } while (microtime(true) < $until);

        throw new \RuntimeException('No other session waited on a lock.');
    }
}
