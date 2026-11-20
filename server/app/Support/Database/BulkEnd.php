<?php

declare(strict_types=1);

namespace App\Support\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Ending many rows at once, as signing everyone out does (docs/design.md SEC-29): it must always finish.
 *
 * A row is ended at now, or at its own moment where that is later, so a clock set back since the row was
 * made never writes an end before it, which the database refuses where a table holds that rule. A pass
 * reads a table's rows not ended yet a chunk at a time, each chunk in a transaction of its own and each
 * row in a savepoint of its own. Whatever one row throws rolls back that row alone, and the row is logged
 * by its table and row key and counted as refused; a chunk whose commit fails has every key of it counted
 * as refused. Either way the pass goes on, and a row refused once is not tried again in the same run.
 */
final readonly class BulkEnd
{
    /** How many rows are ended in one transaction. */
    public const int CHUNK = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  Holds each chunk's transaction and each row's savepoint. Its default connection is asked at each call.
     * @param  LoggerInterface  $log  Where a refused row is logged.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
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
     * One pass over the rows of a table not ended yet, from its first row to its last, a chunk at a time.
     *
     * @template TRow of Model
     *
     * @param  \Closure(): Builder<TRow>  $open  A query of the rows not ended yet.
     * @param  \Closure(TRow): void  $end  Ends one row.
     * @param  list<array{table: string, id: int}>  $skip  The rows refused earlier in the run, not tried again.
     * @param  ?\Closure(non-empty-list<TRow>): void  $afterChunk  Runs in a chunk's transaction after its rows, given those ended.
     */
    public function pass(\Closure $open, \Closure $end, array $skip = [], ?\Closure $afterChunk = null): BulkEndResult
    {
        $table = $open()->getModel()->getTable();
        $skipped = [];
        foreach ($skip as $row) {
            if ($row['table'] === $table) {
                $skipped[] = $row['id'];
            }
        }
        $result = new BulkEndResult;
        $after = 0;
        do {
            $query = $open()->where('id', '>', $after)->orderBy('id')->limit(self::CHUNK);
            if ($skipped !== []) {
                $query->whereNotIn('id', $skipped);
            }
            $keys = array_values(array_map(static fn (mixed $key): int => is_numeric($key) ? (int) $key : 0, $query->pluck('id')->all()));
            if ($keys === []) {
                break;
            }
            $after = $keys[count($keys) - 1];
            try {
                $chunk = $this->connections->connection()->transaction(function () use ($open, $keys, $end, $afterChunk): BulkEndResult {
                    $ended = [];
                    $chunk = $this->each($open()->whereKey($keys)->orderBy('id')->lockForUpdate()->get(), static function (Model $row) use ($end, &$ended): void {
                        $end($row);
                        $ended[] = $row;
                    });
                    if ($afterChunk !== null && $ended !== []) {
                        $afterChunk($ended);
                    }

                    return $chunk;
                });
            } catch (\Throwable $failure) {
                $chunk = new BulkEndResult(0, array_map(static fn (int $id): array => ['table' => $table, 'id' => $id], $keys));
                $this->log->error('A chunk of rows could not be ended', ['table' => $table, 'firstId' => $keys[0], 'lastId' => $after, 'failure' => self::described($failure)]);
            }
            $result = $result->plus($chunk);
        } while (count($keys) === self::CHUNK);

        return $result;
    }

    /**
     * End each row, each in a savepoint of its own inside the caller's transaction. Whatever a row
     * throws, its savepoint is rolled back before the throw reaches here, and the rest go on.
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
                $this->connections->connection()->transaction(static function () use ($row, $end): void {
                    $end($row);
                });
                $ended++;
            } catch (\Throwable $failure) {
                $key = $row->getKey();
                $id = is_numeric($key) ? (int) $key : 0;
                $refused[] = ['table' => $row->getTable(), 'id' => $id];
                $this->log->error('A row could not be ended', ['table' => $row->getTable(), 'id' => $id, 'failure' => self::described($failure)]);
            }
        }

        return new BulkEndResult($ended, $refused);
    }

    /**
     * What a failure is said to be in the log: a database's failure as {@see DatabaseFailure} describes it,
     * which holds no value, and any other by its class alone, since its message could hold one.
     *
     * @param  \Throwable  $failure  What was thrown.
     */
    public static function described(\Throwable $failure): string
    {
        return $failure instanceof \PDOException ? DatabaseFailure::describe($failure) : $failure::class;
    }
}
