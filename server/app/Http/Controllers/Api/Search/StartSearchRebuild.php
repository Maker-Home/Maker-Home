<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Search;

use App\Http\Requests\Search\StartSearchRebuildRequest;
use App\Http\Resources\Search\SearchRebuild;
use App\Services\Search\SearchRebuilds;
use App\Support\Refusal;

/**
 * Order the search copy rebuilt from the records (docs/design.md ADM-13, R602): an admin's page of search
 * calls it when the admin rebuilds one group or all of them. It answers at once with what was ordered, and
 * a worker writes every document of the group again and removes what has no record; readSearchState says
 * while it runs. It writes no record. Where search is not set up it is refused, and so it is while another
 * run brings the copy in step, a rebuild or the hourly catch-up.
 */
final readonly class StartSearchRebuild
{
    /**
     * @param  SearchRebuilds  $rebuilds  Orders the rebuild.
     */
    public function __construct(private SearchRebuilds $rebuilds) {}

    /**
     * Order it.
     *
     * @param  StartSearchRebuildRequest  $request  The group, or none for all.
     * @return SearchRebuild|Refusal A refusal with code `unavailable` where search is not set up, or
     *                               `searchRunInProgress` while another run brings the copy in step.
     */
    public function __invoke(StartSearchRebuildRequest $request): SearchRebuild|Refusal
    {
        $order = $this->rebuilds->order($request->group());

        return $order instanceof Refusal ? $order : SearchRebuild::of($order);
    }
}
