<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Support\Contract\MayBeLeftOut;

/**
 * One page of an extra item's units, the oldest first, retired ones included (docs/design.md SVC-1,
 * SVC-12, API-5).
 */
final readonly class ItemUnitList
{
    /**
     * @param  list<ItemUnit>  $items  The units, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many records the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {}
}
