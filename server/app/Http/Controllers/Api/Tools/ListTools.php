<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Contracts\Permissions\LimitedReach;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Tools\ListToolsRequest;
use App\Http\Resources\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Places\PlaceAnswers;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the tools (docs/design.md ACC-29, ACC-12, D284, D285): every tool the caller may see, retired ones
 * included, by name, each with its area and whether it is in service, read up the tree. The Tools page
 * reads it, and so does the form that locates hardware. An area's steward is given the tools of their own
 * area and of every area inside it alone. A row does not carry the hardware located there, which a tool's
 * read does.
 */
final readonly class ListTools
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  Areas  $areas  The area a filter names, and the areas a limited caller reaches.
     * @param  PlaceAnswers  $answers  Each row.
     * @param  LimitedReach  $limits  Which areas a limited caller's holdings name.
     */
    public function __construct(
        private Tools $tools,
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
        $within = $this->limits->limitedTo(Caller::of($request), Permission::AccessToolView, HoldingLimitType::Area);
        $area = $request->areaId() === null ? null : $this->areas->record($request->areaId());
        if ($request->areaId() !== null && $area === null) {
            return Page::empty($request->page());
        }
        $page = $this->tools->page(
            $request->page(),
            $within === null ? null : $this->areas->keysWithin($within),
            $area === null ? null : $this->areas->keysWithin([$area->public_id]),
            $request->inService(),
        );
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->answers->toolRows($page->items));
    }
}
