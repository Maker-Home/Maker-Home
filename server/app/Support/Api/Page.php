<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Contract\MayBeLeftOut;

/**
 * One page of a list: its items, the cursor of the next page, null on the last, the cursor of the page
 * before, null on the first, and the list's total where the caller asked for it (API-5).
 *
 * The total is exactly how many items this caller would be given over every page under the filters sent,
 * counted to {@see CursorPager::COUNT_LIMIT}: past it, `totalSize` is that limit and `totalSizeIsMore` is
 * true. Both are null together, and left out of the answer: when the caller did not ask, and where the
 * count was stopped for its time.
 *
 * @template TItem
 */
final readonly class Page
{
    /**
     * @param  list<TItem>  $items  The items, in the list's order.
     * @param  ?string  $nextCursor  The sealed cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The sealed cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many items the list holds for this caller, at most the count's limit; null when not asked or not counted.
     * @param  ?bool  $totalSizeIsMore  Whether the list holds more than the count's limit; null with the total.
     *
     * @throws \LogicException When one of the two is null and the other is not.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {
        if (($totalSize === null) !== ($totalSizeIsMore === null)) {
            throw new \LogicException('A page carries its total and whether the list holds more together, or neither.');
        }
    }

    /**
     * A page that holds nothing, before anything is read: its total is nought where the caller asked for one.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return self<never>
     */
    public static function empty(PageRequest $page): self
    {
        return self::counted([], null, null, $page, 0);
    }

    /**
     * A page of a list whose whole was counted, or held, here: the total is the count, cut at the count's
     * limit, where the caller asked for it.
     *
     * @template TOne
     *
     * @param  list<TOne>  $items  The items, in the list's order.
     * @param  ?string  $nextCursor  The sealed cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The sealed cursor of the page before; null on the first page.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?int  $count  How many items the whole list holds for this caller, after every filter and every
     *                       cut and before the cursor; null where it was not counted.
     * @param  bool  $more  Whether the source holds more than was counted: the total then says it is more.
     * @return self<TOne>
     */
    public static function counted(array $items, ?string $nextCursor, ?string $previousCursor, PageRequest $page, ?int $count, bool $more = false): self
    {
        if (! $page->returnTotalSize || $count === null) {
            return new self($items, $nextCursor, $previousCursor, null, null);
        }

        return new self($items, $nextCursor, $previousCursor, min($count, CursorPager::COUNT_LIMIT), $more || $count > CursorPager::COUNT_LIMIT);
    }

    /**
     * The same page, its cursors and its total kept, with each item turned into what the answer gives.
     *
     * @template TOther
     *
     * @param  list<TOther>  $items  The items, one for each of this page's, in the same order.
     * @return self<TOther>
     *
     * @throws \LogicException When given a different number of items than the page holds, which would make
     *                         the page short of its limit or its total wrong.
     */
    public function withItems(array $items): self
    {
        if (count($items) !== count($this->items)) {
            throw new \LogicException('A page given new items keeps one for each of its own: '.count($this->items).' were read and '.count($items).' given.');
        }

        return new self($items, $this->nextCursor, $this->previousCursor, $this->totalSize, $this->totalSizeIsMore);
    }
}
