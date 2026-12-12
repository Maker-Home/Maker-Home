<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\Search\ListSearchResultsRequest;
use App\Http\Resources\Search\SearchResultList;
use App\Services\Search\SearchResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List one group's lines of a search (docs/design.md ADM-13): a client's "See all" page of one group
 * calls it, first with the `nextCursor` a group of `listSearchGroups` gave, or with none for its first
 * page. The lines are in the order of best match, best first, and the order cannot be changed. It gives
 * no count, and reaches the best 250 documents of the engine's order and no further.
 *
 * The group is asked only for a caller who may list its records: for any other caller, as for words that
 * match nothing, the list is empty. Each line is read from its record as the record's own operation would
 * give it to the caller, and a record the caller may not be given makes no line. Where search is not set
 * up, or with the engine down, it is refused as unavailable.
 */
final readonly class ListSearchResults
{
    /**
     * @param  SearchResources  $search  Answers the search.
     */
    public function __construct(private SearchResources $search) {}

    /**
     * One page of the group's lines.
     *
     * @param  ListSearchResultsRequest  $request  The words and the page.
     * @param  SearchGroup  $searchGroupKey  The group the path names.
     * @return SearchResultList|Refusal `invalidArgument` for a cursor not given for this group and these words, `unavailable` when search is not set up or the engine cannot answer now.
     */
    public function __invoke(ListSearchResultsRequest $request, SearchGroup $searchGroupKey): SearchResultList|Refusal
    {
        $page = $this->search->lines(Caller::of($request), $searchGroupKey, $request->words(), $request->cursor(), $request->limit(), $request->returnTotalSize());

        return $page instanceof Refusal ? $page : SearchResultList::of($page);
    }
}
