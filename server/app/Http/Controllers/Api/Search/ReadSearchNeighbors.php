<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\Search\ReadSearchNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbors;
use App\Services\Search\SearchNeighbors;
use App\Support\Refusal;
use App\Support\Search\SearchResultId;

/**
 * Read where a result stands among its group's lines of a search (docs/design.md ADM-1, ADM-14): the
 * result before it and the result after it, so that a record's page opened from a search can step
 * through the search as through a list. The lines are exactly those `listSearchResults` would give the
 * caller for the same words, to the best 250 documents, and the neighbors are found among them, so they
 * never tell of a record the caller may not be given. A result no longer among the lines keeps the place
 * its link carried. A search answers no count, so there is neither a place nor a total.
 *
 * A group not asked for this caller is refused, naming the group's every-record key, before anything is
 * looked for; a record the caller may not be given is answered as an id that names nothing. Where search is not set up, or with the engine down, it is refused as
 * unavailable. Its largest cost is one call to the engine and one batched read of the group's lines, for
 * at most 250 documents and the record.
 */
final readonly class ReadSearchNeighbors
{
    /**
     * @param  SearchNeighbors  $neighbors  Finds the result's neighbors.
     */
    public function __construct(private SearchNeighbors $neighbors) {}

    /**
     * The result's neighbors.
     *
     * @param  ReadSearchNeighborsRequest  $request  The words and the place the result's link carried.
     * @param  SearchGroup  $searchGroupKey  The group the path names.
     * @param  SearchResultId  $resultId  The record the path names.
     * @return ListNeighbors|Refusal `permissionMissing` for a group not asked for the caller; `notFound` for
     *                               a record the caller may not be given, as for an id of none;
     *                               `unavailable` when search is not set up or the engine cannot answer now.
     */
    public function __invoke(ReadSearchNeighborsRequest $request, SearchGroup $searchGroupKey, SearchResultId $resultId): ListNeighbors|Refusal
    {
        $neighbors = $this->neighbors->neighbors($request, $searchGroupKey, $request->words(), $resultId->id, $request->at());

        return $neighbors instanceof Refusal ? $neighbors : ListNeighbors::of($neighbors);
    }
}
