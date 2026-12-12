<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\ListHardwareRequest;
use App\Http\Resources\Hardware\HardwareList as HardwareListResource;
use App\Services\Hardware\HardwareList;
use App\Services\Hardware\HardwareResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the hardware (docs/design.md D38, INT-14, HW-5): every piece the caller may see, by name, retired
 * ones included, each with where it is located, where it stands, when it was last seen and what it
 * shows. An area's steward is given the hardware of their own area and of every area inside
 * it alone, from the one query a piece's place in the list reads too
 * ({@see HardwareList}). The Hardware page reads it when it opens and again every few seconds while it is open.
 */
final readonly class ListHardware
{
    /**
     * @param  HardwareList  $list  The list as the caller is given it.
     * @param  HardwareResources  $resources  The answer for each piece.
     */
    public function __construct(
        private HardwareList $list,
        private HardwareResources $resources,
    ) {}

    /**
     * One page of the hardware.
     *
     * @param  ListHardwareRequest  $request  The filters and the page.
     * @return HardwareListResource|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListHardwareRequest $request): HardwareListResource|Refusal
    {
        $caller = Caller::of($request);
        $page = $this->list->page($request->page(), $request->listFilters(), $caller);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new HardwareListResource($this->resources->of($page->items, $caller), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
