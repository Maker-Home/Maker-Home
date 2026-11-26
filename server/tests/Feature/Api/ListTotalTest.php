<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\RequestMemo;
use App\Support\JobQueue\SectionPager;
use App\Support\Secrets\Keyring;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Psr\Log\LogLevel;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * A list's total (docs/design.md API-5, SEC-48): counted only when asked, cut at the count's ceiling, left
 * out where the database stops the count for its time, and the sum of a list made of sections.
 */
final class ListTotalTest extends TestCase
{
    public function test_a_page_not_asked_for_its_total_runs_no_count_and_carries_none(): void
    {
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $page = $this->pager()->page($this->migrations(), new PageRequest(null, 2));

        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame([null, null], [$page->totalSize, $page->totalSizeIsMore]);
        $this->assertSame([], array_values(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'count('))), 'Nothing is counted.');
    }

    public function test_a_page_asked_for_its_total_counts_the_whole_list_on_every_page(): void
    {
        $whole = $this->migrations()->count();
        $first = $this->pager()->page($this->migrations(), new PageRequest(null, 2, true));
        $this->assertInstanceOf(Page::class, $first);
        $second = $this->pager()->page($this->migrations(), new PageRequest($first->nextCursor, 2, true));
        $this->assertInstanceOf(Page::class, $second);

        $this->assertSame([[$whole, false], [$whole, false]], [[$first->totalSize, $first->totalSizeIsMore], [$second->totalSize, $second->totalSizeIsMore]], 'The cursor of a page does not shrink the total.');
    }

    public function test_past_the_ceiling_the_total_is_the_ceiling_and_says_the_list_holds_more(): void
    {
        $page = $this->pager()->page($this->numbers(CursorPager::COUNT_LIMIT + 5), new PageRequest(null, 2, true));

        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame([CursorPager::COUNT_LIMIT, true], [$page->totalSize, $page->totalSizeIsMore]);
        $this->assertSame([CursorPager::COUNT_LIMIT, CursorPager::COUNT_LIMIT + 1], [$this->pager()->countUpTo($this->numbers(CursorPager::COUNT_LIMIT)), $this->pager()->countUpTo($this->numbers(CursorPager::COUNT_LIMIT + 5))], 'A count stops one past the ceiling.');
    }

    public function test_a_count_the_database_stops_is_left_out_the_page_is_answered_and_a_warning_is_logged(): void
    {
        $log = new MemoryLogger;
        $pager = new CursorPager($this->app->make(Keyring::class), $log, $this->app->make(Router::class), $this->app->make(OperationDeclarations::class), $this->app->make(RequestMemo::class), 1);
        $slow = DB::query()->fromRaw('generate_series(1, 3) AS numbers(n) CROSS JOIN LATERAL (SELECT pg_sleep(0.05)) AS slept')->select('numbers.n')->orderBy('numbers.n');

        $page = $pager->page($slow, new PageRequest(null, 2, true));

        $this->assertInstanceOf(Page::class, $page);
        $this->assertCount(2, $page->items, 'The page is answered.');
        $this->assertNotNull($page->nextCursor);
        $this->assertSame([null, null], [$page->totalSize, $page->totalSizeIsMore]);
        $this->assertSame(["A list's total was left out: its count ran past its time limit"], $log->messages(LogLevel::WARNING));
        $this->assertSame(1, $this->connection()->selectOne('SELECT 1 AS one')->one, 'The connection answers after the count was stopped.');
        $this->assertNotSame('1ms', $this->connection()->selectOne('SHOW statement_timeout')->statement_timeout, 'The time limit ends with the count.');
    }

    public function test_a_list_made_of_sections_counts_the_sum_of_them(): void
    {
        $sections = [$this->numbers(3), ['a', 'b'], $this->numbers(4)];

        $page = $this->app->make(SectionPager::class)->page($sections, new PageRequest(null, 2, true));

        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame([9, false], [$page->totalSize, $page->totalSizeIsMore]);
    }

    /**
     * The pager as the app makes it.
     */
    private function pager(): CursorPager
    {
        return $this->app->make(CursorPager::class);
    }

    /**
     * Laravel's own record of migrations, which every run's database has, in order.
     */
    private function migrations(): Builder
    {
        return $this->app->make(WorkingStore::class)->table(WorkingTable::Migrations)->orderBy('id');
    }

    /**
     * The numbers from one to a last, in order, made by the database alone.
     *
     * @param  int  $last  The last number.
     */
    private function numbers(int $last): Builder
    {
        return DB::query()->fromRaw('generate_series(1, ?) AS numbers(n)', [$last])->select('n')->orderBy('n');
    }

    /**
     * The database.
     */
    private function connection(): ConnectionInterface
    {
        return $this->app->make(ConnectionResolverInterface::class)->connection();
    }
}
