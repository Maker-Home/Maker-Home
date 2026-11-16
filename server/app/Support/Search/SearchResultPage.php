<?php

declare(strict_types=1);

namespace App\Support\Search;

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
     */
    public function __construct(
        public array $lines,
        public ?string $nextCursor,
    ) {}
}
