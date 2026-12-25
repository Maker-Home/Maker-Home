<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\Search\ListSearchGroupsRequest;
use App\Http\Resources\Search\SearchGroupResults;
use App\Services\Search\SearchResources;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;
use App\Support\Search\SearchGroupPage;

/**
 * List the groups of a search (ADM-13): the groups that have lines, in the fixed order of the groups, each
 * with its first page of lines in the type `listSearchResults` answers, best first, so no client calls once
 * for each group. Each group's `results.nextCursor` goes on in `listSearchResults`.
 *
 * A group is asked only for a caller who may list its records, and matches only the fields the caller may
 * see for every record of it. Each line is read from its record as the record's own operation would give
 * it to the caller, and a record the caller may not be given makes no line, so words that match nothing
 * the caller may read are answered as words that match nothing. The total is the number of groups with
 * lines. A page holds every group when its size is not sent; a cursor holds only for the same words, groups
 * and limit of lines. A search is held to a short limit at the engine; where search is not set up, or with
 * the engine down, it is refused as unavailable, and every list's own filter still works.
 */
final readonly class ListSearchGroups
{
    /**
     * @param  SearchResources  $search  Answers the search.
     * @param  CursorPager  $pager  Pages the groups, held whole.
     */
    public function __construct(
        private SearchResources $search,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the groups with their first lines.
     *
     * @param  ListSearchGroupsRequest  $request  The words, the groups, the limit of lines and the page.
     * @return Page<SearchGroupResults>|Refusal `unavailable` when search is not set up or the engine cannot answer now;
     *                                          `invalidArgument` for a cursor this list did not give for the same search.
     */
    public function __invoke(ListSearchGroupsRequest $request): Page|Refusal
    {
        $words = $request->words();
        $groups = $request->groups();
        $limit = $request->resultLimit();
        $whole = $this->search->groups(Caller::of($request), $words, $groups, $limit);
        if ($whole instanceof Refusal) {
            return $whole;
        }
        $asked = $groups === null ? '' : implode(',', array_map(static fn (SearchGroup $group): string => $group->value, $groups));
        // The cursor holds only for the same search: the words, the groups asked and the limit of lines, by a digest.
        $boundTo = 'searchGroups '.hash('sha256', $words."\n".$asked."\n".$limit);
        $sliced = $this->pager->slice($whole, $request->page(), static fn (SearchGroupPage $group): string => $group->group->value, boundTo: $boundTo);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(SearchGroupResults::of(...), $sliced->items));
    }
}
