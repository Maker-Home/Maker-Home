<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Requests\Areas\ReadAreaNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Areas\Area;
use App\Services\Areas\AreaList;
use App\Support\Api\Caller;

/**
 * Read where an area stands in the list of areas (docs/design.md ADM-1, ACC-29, PRM-5): the areas before and
 * after it under the list's own filters, by name, its place and the total, so that an area's page can step
 * through the list it was opened from. Each neighbor is named by its name, as the list's row names it. The
 * list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, under the list's permission, from the one query both call
 * ({@see AreaList::neighbors()}), which holds the list's sight: an area outside those a steward's holding is
 * limited to is never a neighbor and never counted. The area the path names is refused as reading it refuses
 * it, before anything of the list is read, and as an id that names nothing is. One the filters do not keep
 * now holds its place.
 */
final readonly class ReadAreaNeighbors
{
    /**
     * @param  AreaList  $list  The list as the caller is given it.
     */
    public function __construct(
        private AreaList $list,
    ) {}

    /**
     * The area's place.
     *
     * @param  ReadAreaNeighborsRequest  $request  The list's filters.
     * @param  Area  $areaId  The area the path named.
     */
    public function __invoke(ReadAreaNeighborsRequest $request, Area $areaId): ListNeighbors
    {
        $neighbors = $this->list->neighbors($request->listFilters(), Caller::of($request), $areaId);

        return ListNeighbors::of($neighbors->map(static fn (Area $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }
}
