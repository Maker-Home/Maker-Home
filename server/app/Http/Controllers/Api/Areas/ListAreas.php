<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Contracts\Permissions\LimitedReach;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\ListAreasRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Services\Areas\Areas;
use App\Services\Shops\PlaceAnswers;
use App\Services\Shops\Shops;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the areas (docs/design.md ACC-29, ACC-12): every area the caller may see, retired ones included,
 * by name, each with its shop, whether it is an outside door and whether it is in service. The Areas
 * page reads it, and so do the forms that locate hardware and say where a tool stands. A shop steward is
 * given their own shop's areas alone. A row does not carry the hardware located there, which an area's
 * read does.
 */
final readonly class ListAreas
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  Shops  $shops  The shop a filter names, and a limited caller's shops.
     * @param  PlaceAnswers  $answers  Each row.
     * @param  LimitedReach  $limits  Which shops a limited caller reaches.
     */
    public function __construct(
        private Areas $areas,
        private Shops $shops,
        private PlaceAnswers $answers,
        private LimitedReach $limits,
    ) {}

    /**
     * One page of the areas.
     *
     * @param  ListAreasRequest  $request  The filters and the page.
     * @return Page<AccessArea>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListAreasRequest $request): Page|Refusal
    {
        $within = $this->limits->limitedTo(Caller::of($request), Permission::AccessAreaView, HoldingLimitType::Shop);
        $shop = $request->shopId() === null ? null : $this->shops->record($request->shopId());
        if ($request->shopId() !== null && $shop === null) {
            return new Page([], null);
        }
        $page = $this->areas->page($request->page(), $within === null ? null : $this->shops->keysOf($within), $shop, $request->outsideDoor(), $request->inService());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->areaRows($page->items), $page->nextCursor);
    }
}
