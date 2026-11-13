<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;
use Tests\TestCase;

/**
 * Paging a real query by sealed cursor, over Laravel's own record of migrations, which every run's
 * database has.
 */
final class CursorPagerPagingTest extends TestCase
{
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
        $this->assertSame('malformed', $page->codeText());
        $this->assertSame(['cursor'], array_keys($page->fields));
    }

    public function test_a_cursor_sealed_for_a_list_ordered_otherwise_is_refused_as_malformed(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $foreign = $pager->seal(new Cursor(['name' => 'elsewhere']));

        $page = $pager->page($this->app->make(WorkingStore::class)->table(WorkingTable::Migrations)->orderBy('id'), new PageRequest($foreign, 2));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame('malformed', $page->codeText());
        $this->assertSame(['cursor'], array_keys($page->fields));
    }
}
