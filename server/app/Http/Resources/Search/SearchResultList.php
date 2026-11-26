<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Contract\MayBeLeftOut;
use App\Support\Search\SearchResultPage;

/**
 * One page of a group's lines of a search (docs/design.md ADM-13, API-5): best first. Its total, where it is
 * asked for, counts the lines that passed the check within the 250 places of the engine's order a search
 * reaches; that it is more is the engine's own word that it holds hits past those places, given before any
 * of them is checked.
 */
final readonly class SearchResultList
{
    /**
     * @param  list<SearchResult>  $items  The lines, best first.
     * @param  ?string  $nextCursor  The cursor of the next page, which `listSearchResults` takes; null at the end and at the 250th line, past which no search reaches.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many lines the group gives this caller within the 250 places of the engine's order a search reaches, each checked as a page's lines are; left out unless `returnTotalSize` is sent.
     * @param  ?bool  $totalSizeIsMore  Whether the search engine holds hits past the 250th place, as the engine says it before any hit is checked, so it can be true where none of those would give a line; given with `totalSize`.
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
