<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Contracts\Permissions\LimitedReach;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hardware\ListHardwareRequest;
use App\Http\Resources\Hardware\HardwareList;
use App\Services\Areas\Areas;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the hardware (docs/design.md D38, INT-14, HW-5): every piece the caller may see, by name, retired
 * ones included, each with where it is located, where it stands, when it was last seen, what it shows and
 * its demonstration. An area's steward is given the hardware of their own area and of every area inside
 * it alone. The Hardware page reads it when it opens and again every few seconds while it is open.
 */
final readonly class ListHardware
{
    /**
     * @param  HardwareService  $hardware  The hardware.
     * @param  HardwareAnswers  $answers  The answer for each piece.
     * @param  Tools  $tools  A tool a filter names.
     * @param  Areas  $areas  An area a filter names, and the areas a limited caller reaches.
     * @param  LimitedReach  $limits  Which areas a limited caller's holdings name.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
        private Tools $tools,
        private Areas $areas,
        private LimitedReach $limits,
    ) {}

    /**
     * One page of the hardware.
     *
     * @param  ListHardwareRequest  $request  The filters and the page.
     * @return HardwareList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListHardwareRequest $request): HardwareList|Refusal
    {
        $caller = Caller::of($request);
        $within = $this->limits->limitedTo($caller, Permission::AccessHardwareView, HoldingLimitType::Area);
        $area = $request->areaId() === null ? null : $this->areas->record($request->areaId());
        $locationId = $request->locationId();
        $location = $locationId === null ? null : ($this->tools->record($locationId) ?? $this->areas->record($locationId));
        if (($request->areaId() !== null && $area === null) || ($locationId !== null && $location === null)) {
            $none = Page::empty($request->page());

            return new HardwareList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $page = $this->hardware->page($request->page(), $request->type(), $request->states(), $within === null ? null : $this->areas->keysWithin($within), $area === null ? null : $this->areas->keysWithin([$area->public_id]), $location);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new HardwareList($this->answers->of($page->items, $caller), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
