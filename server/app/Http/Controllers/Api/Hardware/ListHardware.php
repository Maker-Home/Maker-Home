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
use App\Services\Shops\Shops;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the hardware (docs/design.md D38, INT-14, HW-5): every piece the caller may see, by name, retired
 * ones included, each with where it is located, where it stands, when it was last seen, what it shows and
 * its demonstration. A shop steward is given the hardware of their own shop alone. The Hardware page reads it when it opens and again every few seconds while it is open.
 */
final readonly class ListHardware
{
    /**
     * @param  HardwareService  $hardware  The hardware.
     * @param  HardwareAnswers  $answers  The answer for each piece.
     * @param  Shops  $shops  The shop a filter names, and a limited caller's shops.
     * @param  Tools  $tools  A tool a filter names.
     * @param  Areas  $areas  An area a filter names.
     * @param  LimitedReach  $limits  Which shops a limited caller reaches.
     */
    public function __construct(
        private HardwareService $hardware,
        private HardwareAnswers $answers,
        private Shops $shops,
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
        $within = $this->limits->limitedTo($caller, Permission::AccessHardwareView, HoldingLimitType::Shop);
        $shop = $request->shopId() === null ? null : $this->shops->record($request->shopId());
        $locationId = $request->locationId();
        $location = $locationId === null ? null : ($this->tools->record($locationId) ?? $this->areas->record($locationId));
        if (($request->shopId() !== null && $shop === null) || ($locationId !== null && $location === null)) {
            return new HardwareList([], null);
        }
        $page = $this->hardware->page($request->page(), $request->type(), $request->states(), $within === null ? null : $this->shops->keysOf($within), $shop, $location);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new HardwareList($this->answers->of($page->items, $caller), $page->nextCursor);
    }
}
