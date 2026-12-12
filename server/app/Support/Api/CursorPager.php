<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * Pages a list by cursor (docs/design.md API-5, SEC-48, SEC-10), on Laravel's own cursor pagination.
 *
 * Laravel's cursor is the values of the order columns of the page's last row, so it carries row keys,
 * which never leave the server. The cursor a caller is given is that cursor sealed with the keyring:
 * encrypted and authenticated under its own derived key, then written in URL-safe base64. A cursor that
 * was changed, or made under a retired key, is refused as invalidArgument, never read, and so is one sealed
 * here for another list, which lacks a column this list is ordered by. The query must be
 * ordered by columns that make the order total, the last of them unique. A page's cursor forward is made
 * from its last row, and its cursor back from its first; each carries its direction inside the seal, so
 * both are sent back in the one `cursor` field ({@see page()}).
 *
 * It also answers where one row stands in a list, for stepping from a record to the next and the previous
 * of the list a person came from ({@see neighbors()}): nothing is kept, and the list is worked out afresh
 * under its own filter and order each time.
 *
 * It counts a list where the caller asks for its total (API-5, SEC-48): one statement, counted to one past
 * {@see COUNT_LIMIT}, under a time limit of its own, {@see COUNT_MILLISECONDS}, set inside a savepoint
 * that is rolled back either way. A count the database stops is left out, and a warning names the
 * operation and the filters sent, since it is a filter without its index.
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

    /** How far a list's count goes: past it, a list says it holds more than this (SEC-48). */
    public const int COUNT_LIMIT = 10000;

    /** The longest one count may take, in milliseconds, before the database stops it (SEC-48). */
    public const int COUNT_MILLISECONDS = 2000;

    /** PostgreSQL's code for a statement stopped by its time limit. */
    private const string STOPPED_FOR_TIME = '57014';

    /** The part of a held list's cursor that holds the key of the last item given. */
    private const string SLICE_KEY = '_key';

    /** The part of a held list's cursor that holds the place of the last item given. */
    private const string SLICE_PLACE = '_place';

    /** The part of a held list's cursor that holds what the list is bound to. */
    private const string SLICE_BOUND = '_bound';

    /** A held list's cursor's parts, in the order they are written. */
    private const array SLICE_PARTS = [self::SLICE_KEY, self::SLICE_PLACE, self::SLICE_BOUND];

    /** The page fields of a list's request, which are not filters. */
    private const array PAGE_FIELDS = ['cursor', 'limit', 'returnTotalSize'];

    /**
     * @param  Keyring  $keyring  Seals and opens cursors.
     * @param  LoggerInterface  $log  Where a count stopped for its time is told.
     * @param  Router  $router  The request being answered, whose operation and filters a stopped count names.
     * @param  OperationDeclarations  $operations  Names the operation.
     * @param  RequestMemo  $memo  What the request has read, which the count's own rollback leaves.
     * @param  int  $countMilliseconds  The time limit of one count; {@see COUNT_MILLISECONDS} but in a test of the limit.
     */
    public function __construct(
        private Keyring $keyring,
        private LoggerInterface $log,
        private Router $router,
        private OperationDeclarations $operations,
        private RequestMemo $memo,
        private int $countMilliseconds = self::COUNT_MILLISECONDS,
    ) {}

    /**
     * One page of a query, with the query's count as the list's total where the caller asked for it:
     * counted as given, before the cursor, without its order.
     *
     * A cursor that points forward gives the page after the row it was made from. One that points back
     * gives the page before (the rule of a page before, API-5): the `limit` rows just before the row it
     * was made from, read on a copy of the query, since a backward read turns the query's own orders round.
     * Where fewer rows are before it, the first page is answered whole in its place, as if no cursor was
     * sent, so a page with a next page is always full.
     *
     * A query may be a union whose branches are each ordered and cut as the whole is, each through its
     * own index: the union is then ordered by the names its branches select, the cursor's condition is
     * added to every branch, and the total is the count of the second query given beside it, since a
     * union whose branches are cut cannot count itself. Read back, each branch's own order is turned too.
     *
     * @param  EloquentBuilder<covariant Model>|QueryBuilder  $query  The list's query, filtered and ordered.
     * @param  PageRequest  $page  The page asked for.
     * @param  EloquentBuilder<covariant Model>|QueryBuilder|null  $counted  The query whose count is the total, where it is not the list's own query.
     * @return Page<mixed>|Refusal A refusal with code `invalidArgument` when the cursor is not one this server
     *                             sealed for a list ordered as this one is.
     */
    public function page(EloquentBuilder|QueryBuilder $query, PageRequest $page, EloquentBuilder|QueryBuilder|null $counted = null): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        // Counted before the page is read: Laravel's paging adds the cursor's condition to the query itself.
        $total = $page->returnTotalSize ? $this->countUpTo($counted ?? $query) : null;
        try {
            if ($cursor !== null && $cursor->pointsToPreviousItems()) {
                $paginator = $this->backward($query)->cursorPaginate($page->limit, ['*'], 'cursor', $cursor);
                if (count($paginator->items()) < $page->limit) {
                    // Fewer rows are before the cursor than a page holds: the first page is answered whole.
                    $paginator = $query->cursorPaginate($page->limit, ['*'], 'cursor', null);
                }
            } else {
                $paginator = $query->cursorPaginate($page->limit, ['*'], 'cursor', $cursor);
            }
        } catch (\UnexpectedValueException) {
            // Laravel's answer to a cursor that lacks a column the list is ordered by: one another list sealed.
            return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
        }
        $items = array_values($paginator->items());
        $next = $paginator->nextCursor();
        $previous = $paginator->previousCursor();
        if ($items !== []) {
            $next = $next === null ? null : $this->withWholeMoments($next, $items[count($items) - 1]);
            $previous = $previous === null ? null : $this->withWholeMoments($previous, $items[0]);
        }

        return Page::counted($items, $next === null ? null : $this->seal($next), $previous === null ? null : $this->seal($previous), $page, $total);
    }

    /**
     * A copy of a query to read back on: the framework turns the copy's own orders round, and this turns
     * the order of each branch of a union, which the framework leaves, and keeps the branches apart from
     * the query's own, which the framework's paging adds its condition to.
     *
     * @param  EloquentBuilder<covariant Model>|QueryBuilder  $query  The list's query; it is not changed.
     * @return EloquentBuilder<covariant Model>|QueryBuilder
     */
    private function backward(EloquentBuilder|QueryBuilder $query): EloquentBuilder|QueryBuilder
    {
        $copy = clone $query;
        $base = $copy instanceof EloquentBuilder ? $copy->getQuery() : $copy;
        foreach ($base->unions ?? [] as $index => $union) {
            $branch = clone $union['query'];
            $branchBase = $branch instanceof EloquentBuilder ? $branch->getQuery() : $branch;
            if ($branchBase instanceof QueryBuilder) {
                self::turned($branchBase);
            }
            $base->unions[$index]['query'] = $branch;
        }

        return $copy;
    }

    /**
     * The query in the opposite order, so its first row is its last: for a list entered from its end.
     *
     * @template TQuery of EloquentBuilder<covariant Model>|QueryBuilder
     *
     * @param  TQuery  $query  The query; changed in place.
     * @return TQuery The same query.
     *
     * @throws \LogicException When it is ordered by a raw expression, which has no direction to turn.
     */
    public function reversed(EloquentBuilder|QueryBuilder $query): EloquentBuilder|QueryBuilder
    {
        self::turned($query instanceof EloquentBuilder ? $query->getQuery() : $query);

        return $query;
    }

    /**
     * Turn each of a query's orders the other way, in place.
     *
     * @param  QueryBuilder  $base  The query.
     *
     * @throws \LogicException When it is ordered by a raw expression, which has no direction to turn.
     */
    private static function turned(QueryBuilder $base): void
    {
        foreach (['orders', 'unionOrders'] as $which) {
            $orders = $base->{$which};
            if (! is_array($orders)) {
                continue;
            }
            foreach ($orders as $index => $order) {
                if (! is_array($order) || ! isset($order['direction'])) {
                    throw new \LogicException('A list read back is ordered by named columns and expressions, each with its direction.');
                }
                $orders[$index]['direction'] = $order['direction'] === 'asc' ? 'desc' : 'asc';
            }
            $base->{$which} = $orders;
        }
    }

    /**
     * The cursor of a query's row: the page after it, or the page before it, as a page of that query
     * would give it, each moment to the microsecond. For a pager that read the row on its own.
     *
     * @param  EloquentBuilder<covariant Model>|QueryBuilder  $query  The query the row was read from, in the list's order.
     * @param  Model|\stdClass  $row  The row: a model, or a row of a plain query.
     * @param  bool  $pointsToNext  True for the page after the row, false for the page before it.
     */
    public function cursorFor(EloquentBuilder|QueryBuilder $query, Model|\stdClass $row, bool $pointsToNext): Cursor
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $orders = is_array($base->unionOrders) && $base->unionOrders !== [] ? $base->unionOrders : ($base->orders ?? []);
        $columns = [];
        foreach ($orders as $order) {
            if (is_array($order) && isset($order['direction'], $order['column']) && is_string($order['column'])) {
                $columns[] = $order['column'];
            }
        }
        $cursor = (new CursorPaginator([], 1, null, ['parameters' => $columns]))->getCursorForItem($row, $pointsToNext);

        return $this->withWholeMoments($cursor, $row);
    }

    /**
     * One page of a list held whole: worked out in memory, after every filter and every cut, in its order.
     *
     * A cursor holds the key of an item, its place in the list, what the list is bound to and its
     * direction, sealed as every cursor is. The next page's is made from the page's last item and starts
     * after the item with that key; the page before's is made from the page's first item and ends before
     * it, holding the `limit` items just before it, or, where fewer are before it, the first page whole.
     * Where no item has the key now, the place the item stood is used, so a list that lost the item goes
     * on from the one that followed it. A cursor bound to another value (another list, another group,
     * other words) is malformed. The total is the list's length.
     *
     * @template TItem
     *
     * @param  list<TItem>  $whole  The whole list as this caller is given it, in order.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(TItem): string  $keyOf  An item's key: a string no other item of the list has.
     * @param  bool  $more  Whether the source holds more than was read: the total then says it is more.
     * @param  string  $boundTo  What the cursor is bound to: a name of the list, with what it is kept to.
     * @return Page<TItem>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function slice(array $whole, PageRequest $page, \Closure $keyOf, bool $more = false, string $boundTo = ''): Page|Refusal
    {
        $start = 0;
        if ($page->cursor !== null) {
            $start = $this->startOf($page->cursor, $whole, $keyOf, $boundTo, $page->limit);
            if ($start === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $items = array_slice($whole, $start, $page->limit);
        $lastPlace = $start + count($items) - 1;
        $next = $items !== [] && $lastPlace < count($whole) - 1
            ? $this->sliceCursorAfter($keyOf($items[count($items) - 1]), $lastPlace, $boundTo)
            : null;
        $previous = $items !== [] && $start > 0
            ? $this->sliceCursor($keyOf($items[0]), $start, $boundTo, false)
            : null;

        return Page::counted($items, $next, $previous, $page, count($whole), $more);
    }

    /**
     * Where one item stands in a list held whole (docs/design.md ADM-1, R526), as {@see slice()} pages it: the
     * item before it, the item after it, its place from 1 and the list's length. The list is the whole list as
     * this caller is given it, after every filter and every cut, in its order, so an item the caller is not
     * given is never a neighbor and is not counted. An item whose key the list does not hold has no place and
     * nothing on either side, and the total is still the list's length. Nothing is kept: the place is worked
     * out from the list given.
     *
     * @template TItem
     *
     * @param  list<TItem>  $whole  The whole list as this caller is given it, in order.
     * @param  string  $key  The key of the item to place.
     * @param  \Closure(TItem): string  $keyOf  An item's key: a string no other item of the list has.
     * @return Neighbors<TItem>
     */
    public function heldNeighbors(array $whole, string $key, \Closure $keyOf): Neighbors
    {
        $at = null;
        foreach ($whole as $index => $item) {
            if ($keyOf($item) === $key) {
                $at = $index;

                break;
            }
        }
        if ($at === null) {
            /** @var Neighbors<TItem> */
            return new Neighbors(null, null, null, count($whole), false, false);
        }

        /** @var Neighbors<TItem> */
        return new Neighbors($whole[$at - 1] ?? null, $whole[$at + 1] ?? null, $at + 1, count($whole), false, true);
    }

    /**
     * The cursor of a list held whole that goes on after one item: for a list whose first page was not
     * cut by {@see slice()}, as each group of a search of every group is.
     *
     * @param  string  $key  The item's key.
     * @param  int  $place  The item's place in the list, from nought.
     * @param  string  $boundTo  What the cursor is bound to, as {@see slice()} is given it.
     */
    public function sliceCursorAfter(string $key, int $place, string $boundTo = ''): string
    {
        return $this->sliceCursor($key, $place, $boundTo, true);
    }

    /**
     * A cursor of a list held whole, sealed.
     *
     * @param  string  $key  The item's key.
     * @param  int  $place  The item's place in the list, from nought.
     * @param  string  $boundTo  What the cursor is bound to.
     * @param  bool  $pointsToNext  True for the page after the item, false for the page before it.
     */
    private function sliceCursor(string $key, int $place, string $boundTo, bool $pointsToNext): string
    {
        return $this->seal(new Cursor([self::SLICE_KEY => $key, self::SLICE_PLACE => $place, self::SLICE_BOUND => $boundTo], $pointsToNext));
    }

    /**
     * Where a page of a list held whole starts, from the cursor sent.
     *
     * @template TItem
     *
     * @param  string  $sealed  The cursor as sent.
     * @param  list<TItem>  $whole  The whole list.
     * @param  \Closure(TItem): string  $keyOf  An item's key.
     * @param  string  $boundTo  What this list's cursors are bound to.
     * @param  int  $limit  How many items a page holds.
     * @return ?int The place of the page's first item; null for a cursor this list did not give.
     */
    private function startOf(string $sealed, array $whole, \Closure $keyOf, string $boundTo, int $limit): ?int
    {
        $cursor = $this->open($sealed);
        if ($cursor === null) {
            return null;
        }
        $parameters = $cursor->toArray();
        unset($parameters['_pointsToNextItems']);
        if (array_keys($parameters) !== self::SLICE_PARTS) {
            return null;
        }
        $key = $parameters[self::SLICE_KEY];
        $place = $parameters[self::SLICE_PLACE];
        if (! is_string($key) || ! is_int($place) || $place < 0 || $parameters[self::SLICE_BOUND] !== $boundTo) {
            return null;
        }
        $found = null;
        foreach ($whole as $index => $item) {
            if ($keyOf($item) === $key) {
                $found = $index;

                break;
            }
        }
        if ($cursor->pointsToNextItems()) {
            return $found === null ? min($place, count($whole)) : $found + 1;
        }
        // The page before ends where the item stands, or stood; where fewer are before it, the first page.
        $end = $found ?? min($place, count($whole));

        return max(0, $end - $limit);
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
        $previous = $this->reversed($this->beyond($query, $orders, $values, true, false))->limit(1)->get()->first();
        $from = $this->beyond($query, $orders, $values, false, true)->limit(2)->get()->all();
        $inList = $from !== [] && $this->isRow($from[0], $orders, $values);
        $next = $inList ? ($from[1] ?? null) : ($from[0] ?? null);
        $ahead = $this->countUpTo($this->beyond($query, $orders, $values, true, false));
        $total = $this->countUpTo($query);
        $place = $inList && $ahead !== null && $ahead < self::COUNT_LIMIT ? $ahead + 1 : null;

        return new Neighbors($previous, $next, $place, $total === null ? null : min($total, self::COUNT_LIMIT), $total !== null && $total > self::COUNT_LIMIT, $inList);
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
     * How many rows a query holds, counted up to one past {@see COUNT_LIMIT} and no further, in one
     * statement under the count's time limit ({@see limited()}).
     *
     * @param  EloquentBuilder<covariant Model>|QueryBuilder  $query  The query; it is not changed.
     * @return ?int Null where the database stopped the count for its time.
     */
    public function countUpTo(EloquentBuilder|QueryBuilder $query): ?int
    {
        $base = $query instanceof EloquentBuilder ? $query->toBase() : $query;

        return $this->limited($base->getConnection(), static fn (): int => self::cappedCount($query));
    }

    /**
     * How many rows a query holds, counted up to one past {@see COUNT_LIMIT} and no further, in one
     * statement and with no time limit of its own: for a part that counts its rows inside a count that
     * {@see limited()} already runs, as a source of a person's activity does.
     *
     * @param  EloquentBuilder<covariant Model>|QueryBuilder  $query  The query; it is not changed.
     */
    public static function cappedCount(EloquentBuilder|QueryBuilder $query): int
    {
        $base = clone ($query instanceof EloquentBuilder ? $query->toBase() : $query);
        $base->orders = null;
        $base->limit(self::COUNT_LIMIT + 1);

        return $base->newQuery()->fromSub($base, 'counted')->count();
    }

    /**
     * Run one count under the count's time limit, set inside a savepoint on the count's own connection
     * and rolled back either way, so the limit ends with it and nothing of the count is left. The count
     * writes nothing, so its rollback leaves what the request has read ({@see RequestMemo::rollBackReads()}),
     * and the count costs the page its own statements and no other. A count the
     * database stops is answered as null, and a warning names the operation and the filters sent.
     *
     * @param  ConnectionInterface  $connection  The connection the count is read on.
     * @param  \Closure(): int  $count  The count: one statement.
     * @return ?int Null where the database stopped the count for its time.
     *
     * @throws \Throwable What the count threw, where the database did not stop it for its time.
     */
    public function limited(ConnectionInterface $connection, \Closure $count): ?int
    {
        $connection->beginTransaction();
        try {
            $connection->selectOne("SELECT set_config('statement_timeout', ?, true)", [(string) $this->countMilliseconds]);

            return $count();
        } catch (\Throwable $thrown) {
            if (! self::stoppedForTime($thrown)) {
                throw $thrown;
            }
            $this->tellStopped();

            return null;
        } finally {
            $this->memo->rollBackReads(static function () use ($connection): void {
                $connection->rollBack();
            });
        }
    }

    /**
     * Whether a failure, or one of its causes, is the database stopping a statement for its time.
     *
     * @param  \Throwable  $thrown  The failure.
     */
    private static function stoppedForTime(\Throwable $thrown): bool
    {
        for ($cause = $thrown; $cause !== null; $cause = $cause->getPrevious()) {
            if ((string) $cause->getCode() === self::STOPPED_FOR_TIME) {
                return true;
            }
        }

        return false;
    }

    /**
     * Warn that a list's count was stopped for its time, naming the operation and the filters sent, by
     * name alone: a value sent may be a person's words.
     */
    private function tellStopped(): void
    {
        $route = $this->router->current();
        // A route is current only while a request is answered, so the request is there to read.
        $filters = $route instanceof Route ? array_values(array_diff(array_map(strval(...), array_keys($this->router->getCurrentRequest()->query())), self::PAGE_FIELDS)) : [];
        $this->log->warning('A list\'s total was left out: its count ran past its time limit', [
            'operationId' => $route instanceof Route ? $this->operations->operationId($route) : null,
            'filters' => $filters,
            'milliseconds' => $this->countMilliseconds,
        ]);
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
