<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Support\Contract\Example;
use App\Support\Search\SearchGroupPage;

/**
 * A group of a search with its first results (ADM-13).
 */
#[Example(['group' => 'people'])]
final readonly class SearchGroupResults
{
    /**
     * @param  SearchGroup  $group  The group.
     * @param  SearchResultList  $results  Its first page of results, never empty, in the type `listSearchResults` answers.
     */
    public function __construct(
        public SearchGroup $group,
        public SearchResultList $results,
    ) {}

    /**
     * The answer for one group.
     *
     * @param  SearchGroupPage  $group  The group with its page.
     */
    public static function of(SearchGroupPage $group): self
    {
        return new self($group->group, SearchResultList::of($group->page));
    }
}
