<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Search\SearchLinePage;

/**
 * One page of a group's lines of a search (docs/design.md ADM-13, API-5): best first, with no count.
 */
final readonly class SearchLineList
{
    /**
     * @param  list<SearchLine>  $items  The lines, best first.
     * @param  ?string  $nextCursor  The cursor of the next page, which `listSearchLines` takes; null at the end and at the 250th line, past which no search reaches.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}

    /**
     * The answer for one page.
     *
     * @param  SearchLinePage  $page  The page.
     */
    public static function of(SearchLinePage $page): self
    {
        return new self(array_map(SearchLine::of(...), $page->lines), $page->nextCursor);
    }
}
