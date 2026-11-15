<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Str;

/**
 * Pages a list by cursor (docs/design.md API-5, SEC-48, SEC-10), on Laravel's own cursor pagination.
 *
 * Laravel's cursor is the values of the order columns of the page's last row, so it carries row keys,
 * which never leave the server. The cursor a caller is given is that cursor sealed with the keyring:
 * encrypted and authenticated under its own derived key, then written in URL-safe base64. A cursor that
 * was changed, or made under a retired key, is refused as malformed, never read, and so is one sealed
 * here for another list, which lacks a column this list is ordered by. The query must be
 * ordered by columns that make the order total, the last of them unique.
 *
 * It also answers where one row stands in a list, for stepping from a record to the next and the previous
 * of the list a person came from ({@see neighbors()}): nothing is kept, and the list is worked out afresh
 * under its own filter and order each time.
 *
 * Laravel writes a moment into its cursor as text to the second, so a list ordered by a moment would
 * skip, on the next page, the rows made in the same second as the page's last row. A moment is written
 * here with its microseconds and its offset instead.
 */
final readonly class CursorPager
{
    /** The derived key that seals cursors. */
    public const string PURPOSE_NAME = 'listCursor';

    /** How a moment is written into a cursor: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How far the counts of a record's place go: past it, a list says it holds more than this (SEC-48). */
    public const int COUNT_LIMIT = 10000;

    /** How many rows the walk of a list kept to a derived fact reads at once. */
    private const int WALK_CHUNK = 100;

    /**
     * @param  Keyring  $keyring  Seals and opens cursors.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * One page of a query.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The list's query, filtered and ordered.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<mixed>|Refusal A refusal with code `malformed` when the cursor is not one this server
     *                             sealed for a list ordered as this one is.
     */
    public function page(EloquentBuilder|QueryBuilder $query, PageRequest $page): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        try {
            $paginator = $query->cursorPaginate($page->limit, ['*'], 'cursor', $cursor);
        } catch (\UnexpectedValueException) {
            // Laravel's answer to a cursor that lacks a column the list is ordered by: one another list sealed.
            return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
        }
        $items = array_values($paginator->items());
        $next = $paginator->nextCursor();
        if ($next !== null && $items !== []) {
            $next = $this->withWholeMoments($next, $items[count($items) - 1]);
        }

        return new Page($items, $next === null ? null : $this->seal($next));
    }

    /**
     * Where one row stands in a list (docs/design.md ADM-1, R526): the row before it, the row after it,
     * its place and the total, under the list's own filter and order, in four queries. Two read the rows
     * on either side, the second of them at most two rows, the first of which may be the row itself. Two
     * count, the rows ahead of it and the whole list, and each stops past {@see COUNT_LIMIT}.
     *
     * The row is placed by its own values of the order's columns, whether or not it passes the filter
     * now, so a row worked out of its list keeps its place and its neighbors are rows that pass now; it is
     * then not in the list and has no place. Its values are read from the row given, which carries every
     * column the list is ordered by, under the name the order gives it after its last dot.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The list's query, filtered and ordered as for a page, by plain columns that make the order total, none of which holds null.
     * @param  Model|\stdClass  $row  The row, read with every column the list is ordered by.
     * @return Neighbors<mixed> Each neighbor as the query reads a row: a model, or a row of a plain query.
     *
     * @throws \LogicException When the query is ordered by an expression or by nothing, or the row lacks a value of the order.
     */
    public function neighbors(EloquentBuilder|QueryBuilder $query, Model|\stdClass $row): Neighbors
    {
        $orders = $this->orders($query);
        $values = $this->valuesOf($orders, $row);
        $previous = $this->reversed($this->beyond($query, $orders, $values, true, false), $orders)->limit(1)->get()->first();
        $from = $this->beyond($query, $orders, $values, false, true)->limit(2)->get()->all();
        $inList = $from !== [] && $this->isRow($from[0], $orders, $values);
        $next = $inList ? ($from[1] ?? null) : ($from[0] ?? null);
        $ahead = $this->countUpTo($this->beyond($query, $orders, $values, true, false));
        $total = $this->countUpTo($query);
        $place = $inList && $ahead < self::COUNT_LIMIT ? $ahead + 1 : null;

        return new Neighbors($previous, $next, $place, min($total, self::COUNT_LIMIT), $total > self::COUNT_LIMIT, $inList);
    }

    /**
     * Where one row stands in a list kept to a derived fact, which the database cannot count
     * (docs/design.md ADM-1, P6): the list's own walk, each way from the row, reads rows in order in
     * chunks and asks which of them the list keeps, until it finds one or has read the list's own limit
     * of rows that way. It answers no place and no total. The row is placed by its own values of the
     * order's columns, as {@see neighbors()} places it, and is in the list where the query holds it and
     * the list keeps it.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The list's query, filtered and ordered as for a page, but for the derived fact.
     * @param  Model|\stdClass  $row  The row, read with every column the list is ordered by.
     * @param  \Closure(list<Model|\stdClass>): list<Model|\stdClass>  $keep  The rows of a chunk the list keeps, given and answered in order.
     * @param  int  $readLimit  The most rows the walk reads each way, the row itself apart.
     * @return Neighbors<mixed> Each neighbor as the query reads a row.
     *
     * @throws \LogicException When the query is ordered by an expression or by nothing, or the row lacks a value of the order.
     */
    public function neighborsKeptTo(EloquentBuilder|QueryBuilder $query, Model|\stdClass $row, \Closure $keep, int $readLimit): Neighbors
    {
        $orders = $this->orders($query);
        $values = $this->valuesOf($orders, $row);
        $inList = false;
        $next = null;
        $read = 0;
        $after = $this->beyond($query, $orders, $values, false, true);
        $first = true;
        while ($read < $readLimit) {
            // The first chunk starts at the row itself, where the query holds it.
            $asked = min(self::WALK_CHUNK, $readLimit - $read) + ($first ? 1 : 0);
            $chunk = array_values((clone $after)->limit($asked)->get()->all());
            $fetched = count($chunk);
            if ($first && $chunk !== [] && $this->isRow($chunk[0], $orders, $values)) {
                $inList = $keep([$chunk[0]]) !== [];
                array_shift($chunk);
            }
            $first = false;
            $read += count($chunk);
            $next = $keep($chunk)[0] ?? null;
            if ($next !== null || $fetched < $asked || $chunk === []) {
                break;
            }
            $after = $this->beyond($query, $orders, $this->valuesOf($orders, $chunk[count($chunk) - 1]), false, false);
        }
        $previous = null;
        $read = 0;
        $before = $this->beyond($query, $orders, $values, true, false);
        while ($read < $readLimit) {
            $asked = min(self::WALK_CHUNK, $readLimit - $read);
            $chunk = array_values($this->reversed(clone $before, $orders)->limit($asked)->get()->all());
            $read += count($chunk);
            $previous = $keep($chunk)[0] ?? null;
            if ($previous !== null || count($chunk) < $asked) {
                break;
            }
            $before = $this->beyond($query, $orders, $this->valuesOf($orders, $chunk[count($chunk) - 1]), true, false);
        }

        return new Neighbors($previous, $next, null, null, false, $inList);
    }

    /**
     * The columns a query is ordered by, each with whether it runs from last to first.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The query.
     * @return non-empty-list<array{column: string, descending: bool}>
     *
     * @throws \LogicException When it is ordered by an expression, or by nothing.
     */
    private function orders(EloquentBuilder|QueryBuilder $query): array
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $orders = [];
        foreach ($base->orders ?? [] as $order) {
            if (! is_array($order) || ! isset($order['column']) || ! is_string($order['column'])) {
                throw new \LogicException('A list stepped through is ordered by plain columns.');
            }
            $direction = $order['direction'] ?? 'asc';
            $orders[] = ['column' => $order['column'], 'descending' => is_string($direction) && strtolower($direction) === 'desc'];
        }
        if ($orders === []) {
            throw new \LogicException('A list stepped through is ordered.');
        }

        return $orders;
    }

    /**
     * A row's values of the order's columns, a moment written to the microsecond with its offset.
     *
     * @param  list<array{column: string, descending: bool}>  $orders  The order, or a part of it.
     * @param  Model|\stdClass  $row  The row: a model, or a row of a plain query.
     * @return list<mixed>
     *
     * @throws \LogicException When the row lacks a value of a column.
     */
    private function valuesOf(array $orders, Model|\stdClass $row): array
    {
        $values = [];
        foreach ($orders as $order) {
            $column = Str::afterLast($order['column'], '.');
            $value = $row instanceof Model ? $row->getAttribute($column) : ($row->{$column} ?? null);
            if ($value === null) {
                throw new \LogicException("The row has no value of {$column}, which the list is ordered by.");
            }
            $values[] = $value instanceof \DateTimeInterface ? $value->format(self::MOMENT_FORMAT) : $value;
        }

        return $values;
    }

    /**
     * A clone of the query kept to the rows that sort ahead of a row's values, or behind them, and to
     * the row's own values too where asked: each column compared in the order's direction, those before
     * it equal.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The list's query; it is not changed.
     * @param  non-empty-list<array{column: string, descending: bool}>  $orders  The order.
     * @param  list<mixed>  $values  The row's values of the order's columns.
     * @param  bool  $ahead  True for the rows ahead of it, false for those behind.
     * @param  bool  $withRow  Whether rows with exactly its values are kept as well.
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    private function beyond(EloquentBuilder|QueryBuilder $query, array $orders, array $values, bool $ahead, bool $withRow): EloquentBuilder|QueryBuilder
    {
        $kept = clone $query;
        $last = count($orders) - 1;
        $kept->where(static function (EloquentBuilder|QueryBuilder $either) use ($orders, $values, $ahead, $withRow, $last): void {
            foreach (array_keys($orders) as $index) {
                $either->orWhere(static function (EloquentBuilder|QueryBuilder $one) use ($orders, $values, $ahead, $withRow, $last, $index): void {
                    for ($before = 0; $before < $index; $before++) {
                        $one->where($orders[$before]['column'], '=', $values[$before]);
                    }
                    $operator = ($ahead !== $orders[$index]['descending'] ? '<' : '>').($withRow && $index === $last ? '=' : '');
                    $one->where($orders[$index]['column'], $operator, $values[$index]);
                });
            }
        });

        return $kept;
    }

    /**
     * The query in the opposite order, so its first row is the nearest of those ahead.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The query; changed in place.
     * @param  non-empty-list<array{column: string, descending: bool}>  $orders  The list's order.
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    private function reversed(EloquentBuilder|QueryBuilder $query, array $orders): EloquentBuilder|QueryBuilder
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $base->orders = null;
        foreach ($orders as $order) {
            $base->orderBy($order['column'], $order['descending'] ? 'asc' : 'desc');
        }

        return $query;
    }

    /**
     * Whether a row read is the row placed: its value of the last order column, which is unique, is the same.
     *
     * @param  Model|\stdClass  $read  The row read.
     * @param  non-empty-list<array{column: string, descending: bool}>  $orders  The order.
     * @param  list<mixed>  $values  The placed row's values.
     */
    private function isRow(Model|\stdClass $read, array $orders, array $values): bool
    {
        $last = count($orders) - 1;
        $own = $values[$last] ?? null;
        $theirs = $this->valuesOf([$orders[$last]], $read)[0] ?? null;

        return is_scalar($own) && is_scalar($theirs) && (string) $own === (string) $theirs;
    }

    /**
     * How many rows a query holds, counted up to one past {@see COUNT_LIMIT} and no further.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The query; it is not changed.
     */
    private function countUpTo(EloquentBuilder|QueryBuilder $query): int
    {
        $base = clone ($query instanceof EloquentBuilder ? $query->toBase() : $query);
        $base->orders = null;
        $base->limit(self::COUNT_LIMIT + 1);

        return $base->newQuery()->fromSub($base, 'counted')->count();
    }

    /**
     * The cursor that goes on after one row of a page Laravel read, with each of the row's moments as it
     * is stored, to the microsecond: for a list that reads in chunks and stops at a row of its own
     * choosing, as a list kept to a derived fact does.
     *
     * @param  CursorPaginator<array-key, mixed>  $paginator  The chunk the row was read in.
     * @param  Model|\stdClass  $row  The row: a model, or a row of a plain query.
     */
    public function cursorAfter(CursorPaginator $paginator, Model|\stdClass $row): Cursor
    {
        return $this->withWholeMoments($paginator->getCursorForItem($row), $row);
    }

    /**
     * The next page's cursor with each moment of the last row as it is stored, to the microsecond.
     *
     * @param  Cursor  $cursor  Laravel's cursor, made from the last row.
     * @param  object  $last  The page's last row: a model, or a row of a plain query.
     */
    private function withWholeMoments(Cursor $cursor, object $last): Cursor
    {
        $parameters = $cursor->toArray();
        unset($parameters['_pointsToNextItems']);
        foreach (array_keys($parameters) as $name) {
            $column = Str::afterLast($name, '.');
            $value = $last instanceof Model ? $last->getAttribute($column) : ($last->{$column} ?? null);
            if ($value instanceof \DateTimeInterface) {
                $parameters[$name] = $value->format(self::MOMENT_FORMAT);
            }
        }

        return new Cursor($parameters, $cursor->pointsToNextItems());
    }

    /**
     * A cursor as the caller is given it.
     *
     * @param  Cursor  $cursor  Laravel's cursor.
     */
    public function seal(Cursor $cursor): string
    {
        return rtrim(strtr(base64_encode($this->keyring->encrypt($this->purpose(), $cursor->encode())), '+/', '-_'), '=');
    }

    /**
     * Laravel's cursor from what a caller sent, when this server sealed it.
     *
     * @param  string  $sealed  The cursor as sent.
     * @return ?Cursor Null when it was not sealed here, was changed, or cannot be read.
     */
    public function open(string $sealed): ?Cursor
    {
        $stored = base64_decode(strtr($sealed, '-_', '+/'), true);
        if ($stored === false || ! $this->keyring->isEncrypted($stored)) {
            return null;
        }
        try {
            $encoded = $this->keyring->decrypt($this->purpose(), $stored);
        } catch (\RuntimeException) {
            return null;
        }

        return Cursor::fromEncoded($encoded);
    }

    /**
     * The key purpose of cursors.
     */
    private function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }
}
