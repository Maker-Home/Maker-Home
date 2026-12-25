<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Contract\MayBeLeftOut;

/**
 * A page of the check-in tablets that are not retired, by name (HW-11), offered for pointing one at a session.
 */
final readonly class CheckInTabletList
{
    /**
     * @param  list<CheckInTablet>  $items  The tablets, by name.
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
