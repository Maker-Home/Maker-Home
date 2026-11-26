<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use PHPUnit\Framework\TestCase;

/**
 * A page carries its list's total only where it was asked for, cut at the count's ceiling, and keeps it
 * when its items are turned into what the answer gives (docs/design.md API-5).
 */
final class PageTest extends TestCase
{
    public function test_new_items_keep_the_cursors_and_the_total(): void
    {
        $page = Page::counted([1, 2], 'next', 'previous', new PageRequest(null, 2, true), 7);

        $given = $page->withItems(['one', 'two']);

        $this->assertSame([['one', 'two'], 'next', 'previous', 7, false], [$given->items, $given->nextCursor, $given->previousCursor, $given->totalSize, $given->totalSizeIsMore]);
    }

    public function test_new_items_of_a_different_number_are_refused(): void
    {
        $this->expectException(\LogicException::class);

        Page::counted([1, 2], 'next', 'previous', new PageRequest(null, 2, true), 7)->withItems(['one']);
    }

    public function test_a_total_is_given_only_where_asked_and_stops_at_the_ceiling(): void
    {
        $this->assertSame([null, null], self::total(Page::counted([], null, null, new PageRequest(null, 2), 3)));
        $this->assertSame([0, false], self::total(Page::empty(new PageRequest(null, 2, true))));
        $this->assertSame([null, null], self::total(Page::empty(new PageRequest(null, 2))));
        $this->assertSame([CursorPager::COUNT_LIMIT, true], self::total(Page::counted([], null, null, new PageRequest(null, 2, true), CursorPager::COUNT_LIMIT + 1)));
        $this->assertSame([null, null], self::total(Page::counted([], null, null, new PageRequest(null, 2, true), null)), 'A count stopped for its time is left out.');
    }

    /**
     * A page's total and whether the list holds more.
     *
     * @param  Page<mixed>  $page  The page.
     * @return array{0: ?int, 1: ?bool}
     */
    private static function total(Page $page): array
    {
        return [$page->totalSize, $page->totalSizeIsMore];
    }
}
