<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\DatabaseHostDisk;
use App\Support\Database\DatabaseHostDiskProbe;
use App\Support\Database\DiskMeasurement;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;

/**
 * The database host's free disk, asked of PostgreSQL itself through the probe function
 * ({@see DatabaseHostDiskProbe}) over the default connection.
 *
 * Inside a caller's transaction the question is asked under a savepoint, so a missing probe leaves the
 * transaction usable.
 *
 * What a failed probe says is stored as a deferred step's error and answered to an admin, so it holds the
 * SQLSTATE alone: the database's own message names the data directory and the probe's statement, and goes
 * to the log and nowhere else.
 */
final readonly class PostgresHostDisk implements DatabaseHostDisk
{
    /** PostgreSQL's code for a function that does not exist. */
    private const string UNDEFINED_FUNCTION = '42883';

    /** PostgreSQL's code for a missing privilege. */
    private const string NO_PRIVILEGE = '42501';

    /**
     * @param  ConnectionResolverInterface  $connections  The database's connections.
     * @param  LoggerInterface  $log  Where the database's own message of a failed probe is written.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask the database host for its free disk.
     */
    #[\Override]
    public function measure(): DiskMeasurement
    {
        $connection = $this->connections->connection();
        $ask = static fn (ConnectionInterface $asked): mixed => $asked->selectOne('SELECT '.DatabaseHostDiskProbe::FUNCTION_NAME.'() AS free_bytes');
        try {
            $answer = $connection->transactionLevel() > 0 ? $connection->transaction($ask) : $ask($connection);
        } catch (QueryException $failure) {
            return DiskMeasurement::unknown($this->reason($failure));
        }
        $bytes = is_object($answer) ? ($answer->free_bytes ?? null) : null;
        if (! is_int($bytes) && ! (is_string($bytes) && ctype_digit($bytes))) {
            return DiskMeasurement::unknown('the probe gave no figure.');
        }

        return DiskMeasurement::measured((int) $bytes, 'the filesystem of the database\'s data directory');
    }

    /**
     * What a person reads when the probe could not answer, with what to do about it.
     *
     * @param  QueryException  $failure  The failure.
     */
    private function reason(QueryException $failure): string
    {
        $function = DatabaseHostDiskProbe::FUNCTION_NAME.'()';
        $state = (string) $failure->getCode();

        return match ($state) {
            self::UNDEFINED_FUNCTION => "the probe {$function} is not installed in this database. A database superuser runs the statements "
                .'mh db disk-probe prints, which install it and let this account execute it.',
            self::NO_PRIVILEGE => "this account may not execute the probe {$function}. A database superuser runs the statements mh db disk-probe prints.",
            default => $this->failed($function, $state, $failure),
        };
    }

    /**
     * What is said of a probe that failed for any other reason: its SQLSTATE alone. The database's own
     * message, which names the data directory and the probe's statement, is written to the log.
     *
     * @param  string  $function  The probe, as it is called.
     * @param  string  $state  The failure's SQLSTATE.
     * @param  QueryException  $failure  The failure.
     */
    private function failed(string $function, string $state, QueryException $failure): string
    {
        $this->log->warning('The disk probe failed', ['state' => $state, 'reason' => $failure->getPrevious()?->getMessage() ?? $failure->getMessage()]);

        return "the probe {$function} failed with SQLSTATE[{$state}]. The server's log holds the database's own message.";
    }
}
