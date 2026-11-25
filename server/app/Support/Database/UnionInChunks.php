<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\Query\Builder;

/**
 * Reads many queries joined by UNION ALL, in as few statements as the database's bound on values allows.
 * PostgreSQL refuses a statement with more than 65535 bound values, so the queries are sent in runs, in
 * the order given, each run as many queries as fit under {@see BOUND_VALUES} together, and always at
 * least one. For a read of an ordinary size that is one statement; a long read takes a few more, and
 * the rows come back in the same order, run after run.
 */
final class UnionInChunks
{
    /** The most bound values sent in one statement, well under the database's own bound. */
    public const int BOUND_VALUES = 30000;

    /**
     * The rows of the queries, each run of them joined by UNION ALL and read as `$read` reads it.
     *
     * @param  list<Builder>  $queries  The queries, in order.
     * @param  \Closure(Builder): iterable<\stdClass>  $read  Reads one union: its rows, in the order wanted within the run.
     * @return list<\stdClass> Every run's rows, run after run.
     */
    public static function rows(array $queries, \Closure $read): array
    {
        $rows = [];
        foreach (self::runs(array_map(static fn (Builder $query): int => count($query->getBindings()), $queries), self::BOUND_VALUES) as $run) {
            $union = null;
            foreach ($run as $position) {
                $union = $union === null ? $queries[$position] : $union->unionAll($queries[$position]);
            }
            if ($union !== null) {
                foreach ($read($union) as $row) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * The positions of queries of some sizes, in runs that each bind no more than a bound, in order; a
     * query larger than the bound is a run of its own.
     *
     * @param  list<int>  $sizes  The bound values of each query, in order.
     * @param  int  $bound  The most bound values in one run.
     * @return list<list<int>>
     */
    public static function runs(array $sizes, int $bound): array
    {
        $runs = [];
        $run = [];
        $used = 0;
        foreach ($sizes as $position => $size) {
            if ($run !== [] && $used + $size > $bound) {
                $runs[] = $run;
                $run = [];
                $used = 0;
            }
            $run[] = $position;
            $used += $size;
        }
        if ($run !== []) {
            $runs[] = $run;
        }

        return $runs;
    }
}
