<?php

declare(strict_types=1);

namespace App\Http\Resources\Lists;

use App\Support\Api\Neighbors;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * Where a record stands in a list it was opened from (docs/design.md ADM-1, R526): the record before it
 * and the record after it under the list's own filter and order, its place and the list's total, worked
 * out afresh as the list stands now, so each moves with the clock for a list that keeps events until they
 * are over. The one answer of every list that offers stepping through.
 */
#[Example(['previous' => ['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'], 'next' => null, 'place' => 7, 'total' => 142, 'totalIsMore' => false, 'inList' => true])]
final readonly class ListNeighbors
{
    /**
     * @param  ?ListNeighbor  $previous  The record just before it that is in the list now; null at the start.
     * @param  ?ListNeighbor  $next  The record just after it that is in the list now; null at the end.
     * @param  ?int  $place  Its place in the list, from 1; null where it is no longer in the list, where it stands past the count's limit of 10,000, or where the list cannot be counted, as a list kept to one standing cannot.
     * @param  ?int  $total  How many records the list holds, counted to 10,000 and no further; null where the list cannot be counted.
     * @param  bool  $totalIsMore  Whether the list holds more than 10,000 records, so the total is that limit.
     * @param  bool  $inList  Whether the record is in the list now. A record worked out of its list keeps its place by its own values of the order, and its neighbors are those in the list now.
     */
    public function __construct(
        #[Derived] public ?ListNeighbor $previous,
        #[Derived] public ?ListNeighbor $next,
        #[Derived] public ?int $place,
        #[Derived] public ?int $total,
        #[Derived] public bool $totalIsMore,
        #[Derived] public bool $inList,
    ) {}

    /**
     * The answer for a record's place.
     *
     * @param  Neighbors<ListNeighbor>  $neighbors  Its place, with each neighbor named.
     */
    public static function of(Neighbors $neighbors): self
    {
        return new self($neighbors->previous, $neighbors->next, $neighbors->place, $neighbors->total, $neighbors->totalIsMore, $neighbors->inList);
    }
}
