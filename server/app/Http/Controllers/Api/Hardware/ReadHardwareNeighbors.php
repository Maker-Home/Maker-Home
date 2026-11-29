<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\ReadHardwareNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\HardwareList;
use App\Support\Api\Caller;

/**
 * Read where a piece of hardware stands in the list of hardware (docs/design.md ADM-1, HW-5, PRM-5): the
 * pieces before and after it under the list's own filters, by name, its place and the total, so that a
 * piece's page can step through the list it was opened from. Each neighbor is named by its name, as the
 * list's row names it. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, under the list's permission, from the one query both call
 * ({@see HardwareList::neighbors()}), which holds the list's sight: a piece outside the areas a steward's
 * holding is limited to is never a neighbor and never counted. The piece the path names is refused as
 * reading it refuses it, before anything of the list is read, and as an id that names nothing is. One the
 * filters do not keep now holds its place.
 */
final readonly class ReadHardwareNeighbors
{
    /**
     * @param  HardwareList  $list  The list as the caller is given it.
     */
    public function __construct(
        private HardwareList $list,
    ) {}

    /**
     * The piece's place.
     *
     * @param  ReadHardwareNeighborsRequest  $request  The list's filters.
     * @param  Hardware  $hardwareId  The piece the path named.
     */
    public function __invoke(ReadHardwareNeighborsRequest $request, Hardware $hardwareId): ListNeighbors
    {
        $neighbors = $this->list->neighbors($request->listFilters(), Caller::of($request), $hardwareId);

        return ListNeighbors::of($neighbors->map(static fn (Hardware $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }
}
