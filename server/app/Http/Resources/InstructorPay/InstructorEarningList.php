<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Support\Contract\MayBeLeftOut;

/**
 * A page of lines of what instructors earned (docs/design.md INS-4, INS-5), the oldest first.
 */
final readonly class InstructorEarningList
{
    /**
     * @param  list<InstructorEarning>  $items  The lines.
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
