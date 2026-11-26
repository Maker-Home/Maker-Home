<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * Where one record stands in a list (docs/design.md ADM-1, R526): the row before it and the row after it
 * under the list's own filter and order, its place and the list's total. Nothing of it is kept: it is
 * worked out afresh each time it is asked.
 *
 * A count stops at {@see CursorPager::COUNT_LIMIT}: past it the total is that limit and `totalSizeIsMore`
 * is true, and a record that stands further in has no place. A count the database stops for its time
 * leaves the total, or the place, out.
 *
 * @template TItem
 */
final readonly class Neighbors
{
    /**
     * @param  ?TItem  $previous  The row that sorts just ahead of the record and passes the filter now; null at the start.
     * @param  ?TItem  $next  The row that sorts just behind it and passes the filter now; null at the end.
     * @param  ?int  $place  The record's place, from 1; null where it is not in the list, stands past the count's limit, or the list was not counted.
     * @param  ?int  $totalSize  How many rows the list holds, at most the count's limit; null where the count was stopped for its time, and in a search's results, which are stepped through without one.
     * @param  bool  $totalSizeIsMore  Whether the list holds more rows than the count's limit.
     * @param  bool  $inList  Whether the record itself passes the filter now.
     */
    public function __construct(
        public mixed $previous,
        public mixed $next,
        public ?int $place,
        public ?int $totalSize,
        public bool $totalSizeIsMore,
        public bool $inList,
    ) {}

    /**
     * The same place with each neighbor turned into another value, as an answer gives it.
     *
     * @template TOther
     *
     * @param  \Closure(TItem): TOther  $map  Turns one neighbor into its new value.
     * @return self<TOther>
     */
    public function map(\Closure $map): self
    {
        return new self(
            $this->previous === null ? null : $map($this->previous),
            $this->next === null ? null : $map($this->next),
            $this->place,
            $this->totalSize,
            $this->totalSizeIsMore,
            $this->inList,
        );
    }

    /**
     * The place of a record in a list that holds nothing: no neighbors, a total of nought, and the record not in it.
     *
     * @return self<never>
     */
    public static function none(): self
    {
        return new self(null, null, null, 0, false, false);
    }
}
