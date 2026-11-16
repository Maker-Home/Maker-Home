<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Enums\Catalogue\SearchGroup;

/**
 * A group of a search's answer with its first page of lines (docs/design.md ADM-13).
 */
final readonly class SearchGroupPage
{
    /**
     * @param  SearchGroup  $group  The group.
     * @param  SearchResultPage  $page  Its first page, never empty.
     */
    public function __construct(
        public SearchGroup $group,
        public SearchResultPage $page,
    ) {}
}
