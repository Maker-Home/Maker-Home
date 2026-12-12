<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Search;

use App\Http\Requests\Search\ListSearchGroupsRequest;
use App\Http\Resources\Search\SearchGroupList;
use App\Http\Resources\Search\SearchGroupResults;
use App\Services\Search\SearchResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Search every group at once (docs/design.md ADM-13, D212): a client's search box calls it as a person
 * types, and its results page calls it when a search is sent. It answers the groups that have lines, in
 * the fixed order of the groups, each with its first page of lines in the type `listSearchResults` answers,
 * best first, so no client calls once for each group. Each group's `nextCursor` goes on in
 * `listSearchResults`.
 *
 * A group is asked only for a caller who may list its records, and matches only the fields the caller may
 * see for every record of it. Each line is read from its record as the record's own operation would give
 * it to the caller, and a record the caller may not be given makes no line, so words that match nothing
 * the caller may read are answered as words that match nothing. It gives no count. A search is held to
 * a short limit at the engine; where search is not set up, or with the engine down, it is refused
 * as unavailable, and every list's own filter still works.
 */
final readonly class ListSearchGroups
{
    /**
     * @param  SearchResources  $search  Answers the search.
     */
    public function __construct(private SearchResources $search) {}

    /**
     * The groups with their first lines.
     *
     * @param  ListSearchGroupsRequest  $request  The words, the groups and the limit.
     * @return SearchGroupList|Refusal `unavailable` when search is not set up or the engine cannot answer now.
     */
    public function __invoke(ListSearchGroupsRequest $request): SearchGroupList|Refusal
    {
        $groups = $this->search->groups(Caller::of($request), $request->words(), $request->groups(), $request->resultLimit());
        if ($groups instanceof Refusal) {
            return $groups;
        }

        return new SearchGroupList(array_map(SearchGroupResults::of(...), $groups));
    }
}
