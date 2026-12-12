<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Contracts\NamedLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Named locks as PostgreSQL advisory locks, on the default connection.
 *
 * A name becomes one 64-bit key, `hashtextextended(name, 0)`. A wait is made with the server's own
 * `lock_timeout`, set for the one statement inside a savepoint, so a lock that is not taken in time
 * rolls back only that savepoint and leaves a caller's transaction usable; the setting is put back
 * as it was afterwards. A wait of 0 asks with the `try` functions and never waits.
 */
final readonly class PostgresNamedLock implements NamedLock
{
    /** PostgreSQL's code for a lock not taken before `lock_timeout`. */
    private const string LOCK_NOT_AVAILABLE = '55P03';

    /**
     * @param  ConnectionResolverInterface  $connections  The database's connections.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Take a lock until the current transaction ends.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait, 0 for not at all.
     * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it; the default when null.
     *
     * @throws \LogicException When no transaction is open.
     */
    #[\Override]
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
    {
        $connection ??= $this->connections->connection();
        if ($connection->transactionLevel() === 0) {
            throw new \LogicException("The lock {$name} is taken for a transaction, and none is open: it would end at once.");
        }

        return $this->take($connection, $name, $waitSeconds, 'pg_advisory_xact_lock', 'pg_try_advisory_xact_lock');
    }

    /**
     * Take a lock for this connection.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait, 0 for not at all.
     */
    #[\Override]
    public function acquireForSession(string $name, float $waitSeconds): bool
    {
        return $this->take($this->connections->connection(), $name, $waitSeconds, 'pg_advisory_lock', 'pg_try_advisory_lock');
    }

    /**
     * Release one hold of a session lock.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function releaseForSession(string $name): bool
    {
        $answer = $this->connections->connection()->selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0)) AS released', [$name]);

        return is_object($answer) && ($answer->released ?? false) === true;
    }

    /**
     * Whether any connection to this database holds the lock now.
     *
     * @param  string  $name  The lock's name.
     */
    #[\Override]
    public function isHeld(string $name): bool
    {
        // A 64-bit key is kept in pg_locks as its high half in classid and its low half in objid.
        $answer = $this->connections->connection()->selectOne(
            'SELECT EXISTS (
                SELECT 1 FROM pg_locks, (SELECT hashtextextended(?, 0) AS lock_key) AS wanted
                WHERE locktype = \'advisory\' AND granted AND objsubid = 1
                    AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
                    AND classid = ((wanted.lock_key >> 32) & 4294967295)::oid
                    AND objid = (wanted.lock_key & 4294967295)::oid
            ) AS held',
            [$name],
        );

        return is_object($answer) && ($answer->held ?? false) === true;
    }

    /**
     * Take a lock by one of the two pairs of functions.
     *
     * @param  ConnectionInterface  $connection  The connection.
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait, 0 for not at all.
     * @param  string  $waitingFunction  The function that waits.
     * @param  string  $tryFunction  The function that does not.
     */
    private function take(ConnectionInterface $connection, string $name, float $waitSeconds, string $waitingFunction, string $tryFunction): bool
    {
        if ($waitSeconds <= 0) {
            $answer = $connection->selectOne("SELECT {$tryFunction}(hashtextextended(?, 0)) AS taken", [$name]);

            return is_object($answer) && ($answer->taken ?? false) === true;
        }
        $milliseconds = max(1, (int) ceil($waitSeconds * 1000));
        try {
            $connection->transaction(function (ConnectionInterface $inner) use ($name, $milliseconds, $waitingFunction): void {
                $previous = $inner->selectOne("SELECT current_setting('lock_timeout') AS setting");
                $inner->select("SELECT set_config('lock_timeout', ?, true)", [$milliseconds.'ms']);
                $inner->select("SELECT {$waitingFunction}(hashtextextended(?, 0))", [$name]);
                $inner->select("SELECT set_config('lock_timeout', ?, true)", [is_object($previous) ? (string) ($previous->setting ?? '0') : '0']);
            });
        } catch (\Throwable $failure) {
            if (self::isLockTimeout($failure)) {
                return false;
            }
            throw $failure;
        }

        return true;
    }

    /**
     * Whether a failure, or one it wraps, is the server's lock timeout.
     *
     * @param  \Throwable  $failure  The failure.
     */
    private static function isLockTimeout(\Throwable $failure): bool
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && ($cause->errorInfo[0] ?? $cause->getCode()) === self::LOCK_NOT_AVAILABLE) {
                return true;
            }
        }

        return false;
    }
}
