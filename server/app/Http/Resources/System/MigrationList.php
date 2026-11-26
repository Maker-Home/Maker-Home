<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\MayBeLeftOut;

/**
 * One page of the database's migrations (docs/design.md ADM-17, API-5).
 */
final readonly class MigrationList
{
    /**
     * @param  list<Migration>  $items  The migrations, the newest first by name.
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
