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
 * Read where a piece of hardware stands in the list of hardware (ADM-1, HW-5, PRM-5): the pieces before and
 * after it under the list's own filters, by name, its place and the total, so that a page can step through
 * the list it was opened from. It is read as the list is, under the list's permission and from the one
 * query both call, which holds the list's sight: a piece outside the areas a steward's holding is limited to
 * is never a neighbor and never counted. The piece the path names is refused as reading it refuses it,
 * before anything of the list is read, and as an id that names nothing is. One the filters do not keep now
 * holds its place. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadHardwareNeighbors
{
    /**
     * @param  HardwareList  $list  The list as the caller is given it.
     */
    public function __construct(
        private HardwareList $list,
    ) {}

    /** The piece's place in the list, with its neighbors. */
    public function __invoke(ReadHardwareNeighborsRequest $request, Hardware $hardwareId): ListNeighbors
    {
        $neighbors = $this->list->neighbors($request->listFilters(), Caller::of($request), $hardwareId);

        return ListNeighbors::of($neighbors->map(static fn (Hardware $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }
}
