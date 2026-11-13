<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Contracts\DatabaseHostDisk;
use App\Support\Database\DatabaseHostDiskProbe;
use App\Support\Database\DiskMeasurement;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;

/**
 * The database host's free disk, asked of PostgreSQL itself through the probe function
 * ({@see DatabaseHostDiskProbe}) over the default connection.
 *
 * Inside a caller's transaction the question is asked under a savepoint, so a missing probe leaves the
 * transaction usable.
 */
final readonly class PostgresHostDisk implements DatabaseHostDisk
{
    /** PostgreSQL's code for a function that does not exist. */
    private const string UNDEFINED_FUNCTION = '42883';

    /** PostgreSQL's code for a missing privilege. */
    private const string NO_PRIVILEGE = '42501';

    /**
     * @param  ConnectionResolverInterface  $connections  The database's connections.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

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

        return match ((string) $failure->getCode()) {
            self::UNDEFINED_FUNCTION => "the probe {$function} is not installed in this database. A database superuser runs the statements of "
                .DatabaseHostDiskProbe::class.'::installStatements(), then grants this account EXECUTE on it.',
            self::NO_PRIVILEGE => "this account may not execute the probe {$function}. A database superuser grants it EXECUTE on it.",
            default => "the probe {$function} failed: ".$failure->getPrevious()?->getMessage(),
        };
    }
}
