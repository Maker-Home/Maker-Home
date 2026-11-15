<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Support\Search\SearchGroupPage;

/**
 * A group of a search with its first lines (docs/design.md ADM-13).
 */
final readonly class SearchGroupLines
{
    /**
     * @param  SearchGroup  $group  The group.
     * @param  SearchLineList  $lines  Its first page of lines, never empty, in the type `listSearchLines` answers.
     */
    public function __construct(
        public SearchGroup $group,
        public SearchLineList $lines,
    ) {}

    /**
     * The answer for one group.
     *
     * @param  SearchGroupPage  $group  The group with its page.
     */
    public static function of(SearchGroupPage $group): self
    {
        return new self($group->group, SearchLineList::of($group->page));
    }
}
