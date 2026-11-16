<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Search;

use App\Http\Resources\Search\SearchState;
use App\Services\Search\SearchStateReader;

/**
 * Read how search stands (docs/design.md ADM-13, R602): an admin's page of search calls it when it opens.
 * It answers whether search is set up, whether the engine answers now, whether a run is bringing the copy
 * in step, and for each group the records that should have a search document beside the documents the
 * engine holds. An engine that is down is an answer, never a refusal: it is not working, and the
 * documents are not said. Nothing of the copy itself is shown (ADM-14).
 */
final readonly class ReadSearchState
{
    /**
     * @param  SearchStateReader  $state  How search stands.
     */
    public function __construct(private SearchStateReader $state) {}

    /**
     * The state now.
     */
    public function __invoke(): SearchState
    {
        return SearchState::of($this->state->now());
    }
}
