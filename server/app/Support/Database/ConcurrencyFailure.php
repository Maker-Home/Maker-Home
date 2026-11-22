<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * Whether a failure is the database ending a write because another was changing the same records at the
 * same moment (docs/design.md API-28): a deadlock (`40P01`) or a serialization failure (`40001`), after
 * which PostgreSQL advises running the whole transaction again, and a wait for a lock that ran out
 * (`55P03`), which is not run again. Each is read from the SQLSTATE of the driver's failure, on the
 * failure itself or any it wraps, since Laravel wraps the driver's failure (a query's, or a nested
 * transaction's as a deadlock with no code of its own).
 */
final class ConcurrencyFailure
{
    /** PostgreSQL's code for a deadlock. */
    public const string DEADLOCK = '40P01';

    /** PostgreSQL's code for a serialization failure. */
    public const string SERIALIZATION = '40001';

    /** PostgreSQL's code for a lock not taken before `lock_timeout`. */
    public const string LOCK_NOT_AVAILABLE = '55P03';

    /** The seconds a caller is told to wait before it sends a write the database stopped again. */
    public const int RETRY_AFTER_SECONDS = 1;

    /**
     * The SQLSTATE of a deadlock or a serialization failure, where the failure is one or wraps one; null
     * for any other failure.
     *
     * @param  \Throwable  $failure  The failure.
     */
    public static function sqlStateOf(\Throwable $failure): ?string
    {
        return self::stateIn($failure, [self::DEADLOCK, self::SERIALIZATION]);
    }

    /**
     * Whether a failure, or one it wraps, is the server's lock timeout.
     *
     * @param  \Throwable  $failure  The failure.
     */
    public static function isLockTimeout(\Throwable $failure): bool
    {
        return self::stateIn($failure, [self::LOCK_NOT_AVAILABLE]) !== null;
    }

    /**
     * The first of the codes asked for that the driver's failure in a chain carries.
     *
     * @param  \Throwable  $failure  The failure.
     * @param  list<string>  $states  The codes asked for.
     */
    private static function stateIn(\Throwable $failure, array $states): ?string
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if (! $cause instanceof \PDOException) {
                continue;
            }
            $state = (string) ($cause->errorInfo[0] ?? $cause->getCode());
            if (in_array($state, $states, true)) {
                return $state;
            }
        }

        return null;
    }
}
