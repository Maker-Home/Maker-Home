<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use Illuminate\Database\Eloquent\Builder;

/**
 * A query of rows written in the statement itself, as a list of values named `listed`, read as
 * {@see ListedRow} models: for a pager's tests.
 */
final class ListedRows
{
    /**
     * A query of these rows: each its id, its moment and its name.
     *
     * @param  list<array{0: int, 1: string, 2: string}>  $rows  The rows: an id, a moment as PostgreSQL reads one, and a name.
     * @return Builder<ListedRow>
     */
    public static function query(array $rows): Builder
    {
        $values = implode(', ', array_fill(0, count($rows), '(?::bigint, ?::timestamptz, ?::text)'));

        return (new ListedRow)->newQuery()->fromRaw('(VALUES '.$values.') AS listed(id, at, name)', array_merge(...array_map(array_values(...), $rows)));
    }
}
