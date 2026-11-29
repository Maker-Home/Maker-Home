<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Secrets\FrameworkKeys;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Pagination\Cursor;
use Tests\TestCase;

/**
 * A cursor leaves sealed, since it holds row keys, and only a cursor this server sealed is read back.
 */
final class CursorPagerTest extends TestCase
{
    public function test_a_sealed_cursor_opens_and_shows_no_row_key(): void
    {
        $pager = $this->app->make(CursorPager::class);

        $sealed = $pager->seal(new Cursor(['id' => 4711]));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $sealed);
        $this->assertStringNotContainsString('4711', base64_decode(strtr($sealed, '-_', '+/')) ?: '');
        $this->assertLessThanOrEqual(512, strlen($sealed));
        $this->assertSame(4711, $pager->open($sealed)?->parameter('id'));
    }

    public function test_a_changed_or_foreign_cursor_is_not_read(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $sealed = $pager->seal(new Cursor(['id' => 1]));
        $changed = substr($sealed, 0, -2).(str_ends_with($sealed, 'AA') ? 'BB' : 'AA');

        $this->assertNull($pager->open($changed));
        $this->assertNull($pager->open((new Cursor(['id' => 1]))->encode()));
        $this->assertNull($pager->open('not a cursor'));
    }

    public function test_a_page_holds_from_one_to_two_hundred_items_and_fifty_by_default(): void
    {
        $this->assertSame(50, (new PageRequest)->limit);
        $this->assertSame(200, (new PageRequest(null, 200))->limit);
        $this->expectException(\InvalidArgumentException::class);
        new PageRequest(null, 201);
    }

    public function test_the_cursor_is_sealed_under_its_own_derived_key(): void
    {
        $this->assertNotSame(
            $this->app->make(Keyring::class)->derivedKey(new KeyPurpose(CursorPager::PURPOSE_NAME, 1)),
            $this->app->make(Keyring::class)->derivedKey(FrameworkKeys::purpose()),
        );
    }

    public function test_a_list_held_whole_pages_by_key_and_goes_on_from_the_place_of_a_key_that_has_gone(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $key = static fn (string $item): string => $item;
        $first = $pager->slice(['a', 'b', 'c', 'd', 'e'], new PageRequest(null, 2, true), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $first);
        $this->assertSame([['a', 'b'], 5, false], [$first->items, $first->totalSize, $first->totalSizeIsMore]);
        $this->assertIsString($first->nextCursor);

        $second = $pager->slice(['a', 'b', 'c', 'd', 'e'], new PageRequest($first->nextCursor, 2), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $second);
        $this->assertSame(['c', 'd'], $second->items);
        $moved = $pager->slice(['x', 'a', 'b', 'c', 'd', 'e'], new PageRequest($first->nextCursor, 2), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $moved);
        $this->assertSame(['c', 'd'], $moved->items, 'An item added ahead moves nothing: the page starts after the key.');
        $gone = $pager->slice(['a', 'c', 'd', 'e'], new PageRequest($first->nextCursor, 2), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $gone);
        $this->assertSame(['c', 'd'], $gone->items, 'Where the key has gone, the page starts at its place.');

        $last = $pager->slice(['a', 'b', 'c', 'd', 'e'], new PageRequest($second->nextCursor, 2), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $last);
        $this->assertSame([['e'], null], [$last->items, $last->nextCursor]);
    }

    public function test_a_held_list_s_cursor_is_refused_on_what_it_was_not_bound_to_and_its_total_says_more_where_the_source_holds_more(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $key = static fn (string $item): string => $item;
        $first = $pager->slice(['a', 'b', 'c'], new PageRequest(null, 1, true), $key, true, 'one');
        $this->assertInstanceOf(Page::class, $first);
        $this->assertSame([3, true], [$first->totalSize, $first->totalSizeIsMore]);
        $this->assertIsString($first->nextCursor);

        $this->assertInstanceOf(Refusal::class, $pager->slice(['a', 'b', 'c'], new PageRequest($first->nextCursor, 1), $key, boundTo: 'another'));
        $this->assertInstanceOf(Refusal::class, $pager->slice(['a', 'b', 'c'], new PageRequest($pager->seal(new Cursor(['id' => 1])), 1), $key, boundTo: 'one'));
        $this->assertInstanceOf(Page::class, $pager->slice(['a', 'b', 'c'], new PageRequest($pager->sliceCursorAfter('a', 0, 'one'), 1), $key, boundTo: 'one'));
    }

    public function test_a_list_held_whole_goes_back_and_an_item_added_ahead_of_the_first_page_then_back_from_the_second_answers_the_first_page_full(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $key = static fn (string $item): string => $item;
        $letters = ['a', 'b', 'c', 'd', 'e'];
        $first = $pager->slice($letters, new PageRequest(null, 2, true), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $first);
        $this->assertNull($first->previousCursor);
        $second = $pager->slice($letters, new PageRequest($first->nextCursor, 2, true), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $second);
        $third = $pager->slice($letters, new PageRequest($second->nextCursor, 2, true), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $third);
        $this->assertSame([['e'], null], [$third->items, $third->nextCursor]);

        $backToSecond = $pager->slice($letters, new PageRequest($third->previousCursor, 2, true), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $backToSecond);
        $this->assertSame([['c', 'd'], 5], [$backToSecond->items, $backToSecond->totalSize], 'Where nothing changed, the page back is the page that went forward, with the same total.');
        $backToFirst = $pager->slice($letters, new PageRequest($backToSecond->previousCursor, 2, true), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $backToFirst);
        $this->assertSame([['a', 'b'], null, 5], [$backToFirst->items, $backToFirst->previousCursor, $backToFirst->totalSize]);

        $added = $pager->slice(['x', ...$letters], new PageRequest($second->previousCursor, 2), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $added);
        $this->assertSame(['a', 'b'], $added->items, 'The page before is the two just before the page it came from.');
        $this->assertIsString($added->previousCursor);
        $firstAgain = $pager->slice(['x', ...$letters], new PageRequest($added->previousCursor, 2), $key, boundTo: 'letters');
        $this->assertInstanceOf(Page::class, $firstAgain);
        $this->assertSame([['x', 'a'], null], [$firstAgain->items, $firstAgain->previousCursor], 'One item is before it, so the first page is answered whole.');

        $this->assertInstanceOf(Refusal::class, $pager->slice($letters, new PageRequest($second->previousCursor, 2), $key, boundTo: 'other letters'), 'A cursor back is bound as a cursor forward is.');
    }

    public function test_an_item_of_a_list_held_whole_is_placed_between_the_items_beside_it_with_none_beyond_either_end(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $key = static fn (array $item): string => $item['key'];
        $letters = [['key' => 'a'], ['key' => 'b'], ['key' => 'c']];

        $first = $pager->heldNeighbors($letters, 'a', $key);
        $middle = $pager->heldNeighbors($letters, 'b', $key);
        $last = $pager->heldNeighbors($letters, 'c', $key);

        $this->assertSame([null, ['key' => 'b'], 1, 3, false, true], [$first->previous, $first->next, $first->place, $first->totalSize, $first->totalSizeIsMore, $first->inList]);
        $this->assertSame([['key' => 'a'], ['key' => 'c'], 2, 3, true], [$middle->previous, $middle->next, $middle->place, $middle->totalSize, $middle->inList]);
        $this->assertSame([['key' => 'b'], null, 3, 3, true], [$last->previous, $last->next, $last->place, $last->totalSize, $last->inList]);
    }

    public function test_the_one_item_of_a_list_has_nothing_beside_it_and_a_key_the_list_does_not_hold_has_no_place(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $key = static fn (string $item): string => $item;

        $alone = $pager->heldNeighbors(['a'], 'a', $key);
        $unknown = $pager->heldNeighbors(['a', 'b'], 'z', $key);
        $empty = $pager->heldNeighbors([], 'a', $key);

        $this->assertSame([null, null, 1, 1, true], [$alone->previous, $alone->next, $alone->place, $alone->totalSize, $alone->inList]);
        $this->assertSame([null, null, null, 2, false, false], [$unknown->previous, $unknown->next, $unknown->place, $unknown->totalSize, $unknown->totalSizeIsMore, $unknown->inList]);
        $this->assertSame([null, 0, false], [$empty->place, $empty->totalSize, $empty->inList]);
    }

    public function test_an_item_of_a_filtered_list_held_whole_steps_over_the_items_the_filter_took_out_and_one_taken_out_has_no_place(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $key = static fn (string $item): string => $item;
        $kept = array_values(array_filter(['a', 'b', 'c', 'd', 'e'], static fn (string $item): bool => $item !== 'b' && $item !== 'd'));

        $placed = $pager->heldNeighbors($kept, 'c', $key);
        $takenOut = $pager->heldNeighbors($kept, 'b', $key);

        $this->assertSame(['a', 'e', 2, 3], [$placed->previous, $placed->next, $placed->place, $placed->totalSize], 'The items taken out are never beside it, and are not counted.');
        $this->assertSame([null, null, null, 3, false], [$takenOut->previous, $takenOut->next, $takenOut->place, $takenOut->totalSize, $takenOut->inList]);
    }
}
