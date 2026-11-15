<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\Search\ListSearchLinesRequest;
use App\Http\Resources\Search\SearchLineList;
use App\Services\Search\SearchAnswers;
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
 * give it to the caller, and a record the caller may not be given makes no line. With no search plugin in
 * use, or with the engine down, it is refused as unavailable.
 */
final readonly class ListSearchLines
{
    /**
     * @param  SearchAnswers  $search  Answers the search.
     */
    public function __construct(private SearchAnswers $search) {}

    /**
     * One page of the group's lines.
     *
     * @param  ListSearchLinesRequest  $request  The words and the page.
     * @param  SearchGroup  $searchGroupKey  The group the path names.
     * @return SearchLineList|Refusal `malformed` for a cursor not given for this group and these words, `unavailable` when no search plugin is in use or the engine cannot answer now.
     */
    public function __invoke(ListSearchLinesRequest $request, SearchGroup $searchGroupKey): SearchLineList|Refusal
    {
        $page = $this->search->lines(Caller::of($request), $searchGroupKey, $request->words(), $request->cursor(), $request->limit());

        return $page instanceof Refusal ? $page : SearchLineList::of($page);
    }
}
