<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Support\Contract\MayBeLeftOut;

/**
 * One page of a group's lines (docs/design.md ADM-13): the lines, best first, each read through its
 * record's own reader as the caller, and the cursor of the page after, given only where a further line
 * passed that same check. It carries no count.
 */
final readonly class SearchResultPage
{
    /**
     * @param  list<SearchResult>  $lines  The lines, best first.
     * @param  ?string  $nextCursor  The cursor of the next page; null at the end and at the deepest line a search reaches.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many records the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     */
    public function __construct(
        public array $lines,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {}
}
