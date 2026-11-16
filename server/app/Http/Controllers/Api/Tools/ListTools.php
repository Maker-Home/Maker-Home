<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Contracts\Permissions\LimitedReach;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Tools\ListToolsRequest;
use App\Http\Resources\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Shops\PlaceAnswers;
use App\Services\Shops\Shops;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the tools (docs/design.md ACC-29, ACC-12): every tool the caller may see, retired ones included,
 * by name, each with its shop, its area and whether it is in service. The Tools page reads it, and so
 * does the form that locates hardware. A shop steward is given their own shop's tools alone. A row does
 * not carry the hardware located there, which a tool's read does.
 */
final readonly class ListTools
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  Shops  $shops  The shop a filter names, and a limited caller's shops.
     * @param  Areas  $areas  The area a filter names.
     * @param  PlaceAnswers  $answers  Each row.
     * @param  LimitedReach  $limits  Which shops a limited caller reaches.
     */
    public function __construct(
        private Tools $tools,
        private Shops $shops,
        private Areas $areas,
        private PlaceAnswers $answers,
        private LimitedReach $limits,
    ) {}

    /**
     * One page of the tools.
     *
     * @param  ListToolsRequest  $request  The filters and the page.
     * @return Page<Tool>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListToolsRequest $request): Page|Refusal
    {
        $within = $this->limits->limitedTo(Caller::of($request), Permission::AccessToolView, HoldingLimitType::Shop);
        $shop = $request->shopId() === null ? null : $this->shops->record($request->shopId());
        $area = $request->areaId() === null ? null : $this->areas->record($request->areaId());
        if (($request->shopId() !== null && $shop === null) || ($request->areaId() !== null && $area === null)) {
            return new Page([], null);
        }
        $page = $this->tools->page($request->page(), $within === null ? null : $this->shops->keysOf($within), $shop, $area, $request->inService());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->toolRows($page->items), $page->nextCursor);
    }
}
