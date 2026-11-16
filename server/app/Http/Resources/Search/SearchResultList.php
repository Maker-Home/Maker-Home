<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Search\SearchResultPage;

/**
 * One page of a group's lines of a search (docs/design.md ADM-13, API-5): best first, with no count.
 */
final readonly class SearchResultList
{
    /**
     * @param  list<SearchResult>  $items  The lines, best first.
     * @param  ?string  $nextCursor  The cursor of the next page, which `listSearchResults` takes; null at the end and at the 250th line, past which no search reaches.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}

    /**
     * The answer for one page.
     *
     * @param  SearchResultPage  $page  The page.
     */
    public static function of(SearchResultPage $page): self
    {
        return new self(array_map(SearchResult::of(...), $page->lines), $page->nextCursor);
    }
}
