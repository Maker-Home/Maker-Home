<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Support\Contract\MayBeLeftOut;

/**
 * One page of a group's lines (docs/design.md ADM-13): the lines, best first, each read through its
 * record's own reader as the caller, and the cursor of the page after, given only where a further line
 * passed that same check; and, where asked for, the count of the lines that passed it within the deepest
 * place a search reaches, with whether the engine holds hits past that place, as it says before any check.
 */
final readonly class SearchResultPage
{
    /**
     * @param  list<SearchResult>  $lines  The lines, best first.
     * @param  ?string  $nextCursor  The cursor of the next page; null at the end and at the deepest line a search reaches.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many lines the group gives the caller within the deepest place a search reaches, each checked as a page's are; null unless asked for.
     * @param  ?bool  $totalSizeIsMore  Whether the engine holds hits past that place, as it says before any is checked; null unless asked for.
     */
    public function __construct(
        public array $lines,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {}
}
