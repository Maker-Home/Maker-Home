<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\Cursor;
use Tests\Support\Api\ListedRows;
use Tests\TestCase;

/**
 * Paging a real query by sealed cursor, forward and back, over Laravel's own record of migrations, which
 * every run's database has, and over lists of values written in the statement.
 */
final class CursorPagerPagingTest extends TestCase
{
    /** A moment the rows of a list share where their moment is not what the test is about. */
    private const string AT = '2001-02-03 04:05:06.5+00';

    public function test_each_page_follows_the_one_before_until_the_last_says_so(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $store = $this->app->make(WorkingStore::class);
        $all = $store->table(WorkingTable::Migrations)->orderBy('id')->pluck('migration')->all();
        $this->assertGreaterThan(2, count($all));

        $seen = [];
        $cursor = null;
        do {
            $page = $pager->page($store->table(WorkingTable::Migrations)->orderBy('id'), new PageRequest($cursor, 2));
            $this->assertInstanceOf(Page::class, $page);
            foreach ($page->items as $row) {
                $this->assertIsObject($row);
                $seen[] = ((array) $row)['migration'];
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        $this->assertSame($all, $seen);
    }

    public function test_a_cursor_not_sealed_here_is_refused_as_malformed(): void
    {
        $page = $this->app->make(CursorPager::class)->page($this->app->make(WorkingStore::class)->table(WorkingTable::Migrations)->orderBy('id'), new PageRequest('eyJpZCI6MX0', 2));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame('invalidArgument', $page->codeText());
        $this->assertSame(['cursor'], array_keys($page->fields));
    }

    public function test_a_cursor_sealed_for_a_list_ordered_otherwise_is_refused_as_malformed(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $foreign = $pager->seal(new Cursor(['name' => 'elsewhere']));

        $page = $pager->page($this->app->make(WorkingStore::class)->table(WorkingTable::Migrations)->orderBy('id'), new PageRequest($foreign, 2));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame('invalidArgument', $page->codeText());
        $this->assertSame(['cursor'], array_keys($page->fields));
    }

    public function test_a_union_of_branches_each_cut_pages_in_the_union_s_order_and_counts_by_the_query_beside_it(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $store = $this->app->make(WorkingStore::class);
        $all = array_map(intval(...), $store->table(WorkingTable::Migrations)->orderByDesc('id')->pluck('id')->all());
        $this->assertGreaterThan(4, count($all));
        // Two branches, each through its own condition, newest first and cut at one more than the page.
        $union = static function (int $limit) use ($store): Builder {
            $even = $store->table(WorkingTable::Migrations)->select(['id'])->whereRaw('id % 2 = 0')->orderByDesc('id')->limit($limit + 1);

            return $even->union($store->table(WorkingTable::Migrations)->select(['id'])->whereRaw('id % 2 = 1')->orderByDesc('id')->limit($limit + 1));
        };

        $read = static function (?string $cursor) use ($pager, $union): Page|Refusal {
            return $pager->page($union(2)->orderByDesc('id'), new PageRequest($cursor, 2, true), $union(CursorPager::COUNT_LIMIT));
        };
        [$forward, $previous] = $this->walk($read);
        $back = $this->walkBack($read, $previous);

        $this->assertSame($all, array_merge(...array_column($forward, 'ids')), 'Every row once, newest first, though each branch reads one page more than the page.');
        $this->assertSame([count($all)], array_values(array_unique(array_column([...$forward, ...$back], 'total'))), 'The total is the count of the query given beside the union, whichever way a page was reached.');
        $this->assertSame(array_slice(array_column($forward, 'ids'), 0, -1), array_reverse(array_column($back, 'ids')), 'Read back, each branch is read in the other order too, and the pages are the pages that went forward.');
    }

    public function test_an_item_added_ahead_of_the_first_page_then_back_from_the_second_answers_the_first_page_full(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $rows = [[1, self::AT, 'one'], [2, self::AT, 'two'], [3, self::AT, 'three'], [4, self::AT, 'four']];
        $first = $pager->page(ListedRows::query($rows)->orderBy('id'), new PageRequest(null, 2));
        $this->assertInstanceOf(Page::class, $first);
        $this->assertNull($first->previousCursor);
        $second = $pager->page(ListedRows::query($rows)->orderBy('id'), new PageRequest($first->nextCursor, 2));
        $this->assertInstanceOf(Page::class, $second);
        $this->assertSame([3, 4], self::ids($second));
        $added = [[0, self::AT, 'nought'], ...$rows];

        $back = $pager->page(ListedRows::query($added)->orderBy('id'), new PageRequest($second->previousCursor, 2));
        $this->assertInstanceOf(Page::class, $back);
        $this->assertSame([1, 2], self::ids($back), 'The page before is the two just before the page it came from.');
        $this->assertIsString($back->previousCursor);
        $firstAgain = $pager->page(ListedRows::query($added)->orderBy('id'), new PageRequest($back->previousCursor, 2));
        $this->assertInstanceOf(Page::class, $firstAgain);

        $this->assertSame([[0, 1], null], [self::ids($firstAgain), $firstAgain->previousCursor], 'One row is before it, so the first page is answered whole.');
        $this->assertIsString($firstAgain->nextCursor);
    }

    public function test_rows_of_one_second_go_back_whole(): void
    {
        $pager = $this->app->make(CursorPager::class);
        // Six rows in one second, the later moments with the lower ids, so a moment cut to the second would repeat or skip one.
        $rows = [];
        foreach (range(1, 6) as $n) {
            $rows[] = [$n, '2001-02-03 04:05:06.'.sprintf('%06d', 700000 - 100000 * $n).'+00', "row {$n}"];
        }
        $read = static fn (?string $cursor): Page|Refusal => $pager->page(ListedRows::query($rows)->orderByDesc('at')->orderByDesc('id'), new PageRequest($cursor, 2, true));

        [$forward, $previous] = $this->walk($read);
        $back = $this->walkBack($read, $previous);

        $this->assertSame([[1, 2], [3, 4], [5, 6]], array_column($forward, 'ids'));
        $this->assertSame([[1, 2], [3, 4]], array_reverse(array_column($back, 'ids')));
        $this->assertSame([6], array_values(array_unique(array_column([...$forward, ...$back], 'total'))));
    }

    public function test_a_list_ordered_by_a_joined_column_walks_back(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $rows = [[1, self::AT, 'one'], [2, self::AT, 'two'], [3, self::AT, 'three'], [4, self::AT, 'four'], [5, self::AT, 'five']];
        // Each row's owner, by a name that sorts otherwise than the rows' ids, two of them the same.
        $owners = "(VALUES (1, 'Morgan'), (2, 'Avery'), (3, 'Morgan'), (4, 'Casey'), (5, 'Blake')) AS owners(listed_id, owner_name)";
        $read = static fn (?string $cursor): Page|Refusal => $pager->page(
            ListedRows::query($rows)->select(['listed.*', 'owners.owner_name'])->join(new Expression($owners), 'owners.listed_id', '=', 'listed.id')->orderBy('owners.owner_name')->orderBy('listed.id'),
            new PageRequest($cursor, 2),
        );

        [$forward, $previous] = $this->walk($read);
        $back = $this->walkBack($read, $previous);

        $this->assertSame([[2, 5], [4, 1], [3]], array_column($forward, 'ids'));
        $this->assertSame([[2, 5], [4, 1]], array_reverse(array_column($back, 'ids')));
    }

    public function test_a_cursor_back_is_bound_as_a_cursor_forward_is(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $rows = [];
        foreach (range(1, 8) as $n) {
            $rows[] = [$n, self::AT, $n % 2 === 0 ? 'even' : 'odd'];
        }
        $even = static fn (): EloquentBuilder => ListedRows::query($rows)->where('name', 'even')->orderBy('id');
        $first = $pager->page($even(), new PageRequest(null, 2));
        $this->assertInstanceOf(Page::class, $first);
        $second = $pager->page($even(), new PageRequest($first->nextCursor, 2));
        $this->assertInstanceOf(Page::class, $second);
        $this->assertIsString($second->previousCursor);

        $otherOrder = $pager->page(ListedRows::query($rows)->orderBy('name')->orderBy('id'), new PageRequest($second->previousCursor, 2));
        $this->assertInstanceOf(Refusal::class, $otherOrder, 'A list ordered otherwise refuses it.');
        $this->assertSame('invalidArgument', $otherOrder->codeText());
        $otherFilter = $pager->page(ListedRows::query($rows)->where('name', 'odd')->orderBy('id'), new PageRequest($second->previousCursor, 2));
        $this->assertInstanceOf(Page::class, $otherFilter);
        $this->assertSame([3, 5], self::ids($otherFilter), 'Under another filter it reaches only the rows that filter gives, just before the row it was made from.');
    }

    /**
     * Walk a list from its first page to its last.
     *
     * @param  \Closure(?string): (Page<mixed>|Refusal)  $read  Reads the page a cursor names.
     * @return array{0: list<array{ids: list<int>, total: ?int}>, 1: ?string} The pages, and the last one's cursor back.
     */
    private function walk(\Closure $read): array
    {
        $pages = [];
        $cursor = null;
        $previous = null;
        do {
            $page = $read($cursor);
            $this->assertInstanceOf(Page::class, $page);
            $this->assertSame($pages === [], $page->previousCursor === null, 'Only the first page has no page before it.');
            $pages[] = ['ids' => self::ids($page), 'total' => $page->totalSize];
            $previous = $page->previousCursor;
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return [$pages, $previous];
    }

    /**
     * Walk a list back from a cursor to its first page.
     *
     * @param  \Closure(?string): (Page<mixed>|Refusal)  $read  Reads the page a cursor names.
     * @param  ?string  $cursor  The last page's cursor back.
     * @return list<array{ids: list<int>, total: ?int}> The pages before the last, nearest first.
     */
    private function walkBack(\Closure $read, ?string $cursor): array
    {
        $pages = [];
        while ($cursor !== null) {
            $page = $read($cursor);
            $this->assertInstanceOf(Page::class, $page);
            $this->assertIsString($page->nextCursor, 'A page reached going back has a page after it.');
            $pages[] = ['ids' => self::ids($page), 'total' => $page->totalSize];
            $cursor = $page->previousCursor;
        }

        return $pages;
    }

    /**
     * The ids of a page's rows.
     *
     * @param  Page<mixed>  $page  The page.
     * @return list<int>
     */
    private static function ids(Page $page): array
    {
        return array_map(static fn (mixed $row): int => $row instanceof Model ? (int) $row->getAttribute('id') : (int) ((array) $row)['id'], $page->items);
    }
}
