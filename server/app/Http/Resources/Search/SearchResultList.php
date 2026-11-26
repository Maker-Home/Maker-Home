<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Contract\MayBeLeftOut;
use App\Support\Search\SearchResultPage;

/**
 * One page of a group's lines of a search (docs/design.md ADM-13, API-5): best first, with no count.
 */
final readonly class SearchResultList
{
    /**
     * @param  list<SearchResult>  $items  The lines, best first.
     * @param  ?string  $nextCursor  The cursor of the next page, which `listSearchResults` takes; null at the end and at the 250th line, past which no search reaches.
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

    /**
     * The answer for one page.
     *
     * @param  SearchResultPage  $page  The page.
     */
    public static function of(SearchResultPage $page): self
    {
        return new self(array_map(SearchResult::of(...), $page->lines), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
