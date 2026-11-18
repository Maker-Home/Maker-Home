<?php

declare(strict_types=1);

namespace App\Support\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;

/**
 * Ending many rows at once, as signing everyone out does (docs/design.md SEC-29): it must always finish.
 *
 * A row is ended at now, or at its own moment where that is later, so a clock set back since the row was
 * made never writes an end before it, which the database refuses where a table holds that rule. Each row
 * is ended in a savepoint of its own inside the caller's transaction: a row the database still refuses is
 * rolled back alone, logged by its table and row key, and counted, and the rest go on.
 */
final readonly class BulkEnd
{
    /**
     * @param  ConnectionInterface  $database  Holds the savepoint of each row.
     * @param  LoggerInterface  $log  Where a refused row is logged.
     */
    public function __construct(
        private ConnectionInterface $database,
        private LoggerInterface $log,
    ) {}

    /**
     * The moment a row is ended at: now, or the row's own moment where the clock was set back past it.
     *
     * @param  CarbonImmutable  $now  The time now.
     * @param  CarbonImmutable  $made  The row's own moment.
     */
    public static function at(CarbonImmutable $now, CarbonImmutable $made): CarbonImmutable
    {
        return $made->greaterThan($now) ? $made : $now;
    }

    /**
     * End each row, each in a savepoint of its own inside the caller's transaction.
     *
     * @template TRow of Model
     *
     * @param  iterable<TRow>  $rows  The rows, locked by the caller.
     * @param  \Closure(TRow): void  $end  Ends one row.
     */
    public function each(iterable $rows, \Closure $end): BulkEndResult
    {
        $ended = 0;
        $refused = [];
        foreach ($rows as $row) {
            try {
                $this->database->transaction(static function () use ($row, $end): void {
                    $end($row);
                });
                $ended++;
            } catch (QueryException $failure) {
                $key = $row->getKey();
                $id = is_int($key) ? $key : (int) (is_string($key) ? $key : 0);
                $refused[] = ['table' => $row->getTable(), 'id' => $id];
                $this->log->error('A row could not be ended', ['table' => $row->getTable(), 'id' => $id, 'failure' => DatabaseFailure::describe($failure)]);
            }
        }

        return new BulkEndResult($ended, $refused);
    }
}
