<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\Permissions\LimitedAuthorization;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The list of tools as a caller is given it (docs/design.md ACC-29, ACC-12, PRM-5, ADM-1): one page of it,
 * and a tool's place in it, both read from one query ({@see query()}), which holds the list's sight and its
 * filters and nowhere else. A caller who holds `access.tool.view` for every record, as good standing gives
 * it, is given every tool, those not retired unless the retired ones alone are asked; a caller whose holding is limited to areas is given the
 * tools of their areas and of every area inside them alone, and nothing where their roles' powers are not
 * live. Each filter narrows that reach and never widens it, and a filter that names an area that does not
 * exist keeps nothing.
 */
final readonly class ToolList
{
    /**
     * @param  Tools  $tools  The tools' query, by name and then by row key.
     * @param  Areas  $areas  An area a filter names, and the areas a limited caller reaches.
     * @param  LimitedAuthorization  $limits  Which areas a limited caller's holdings name.
     * @param  CursorPager  $pager  The page, and the neighbors.
     */
    public function __construct(
        private Tools $tools,
        private Areas $areas,
        private LimitedAuthorization $limits,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the list as the caller is given it.
     *
     * @param  PageRequest  $page  The page.
     * @param  ToolListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @return Page<Tool>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ToolListFilters $filters, Caller $caller): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->query($filters, $caller);

        /** @var Page<Tool>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * A tool's place in the list as {@see Page()} gives it to the caller, from the same query: the tools on
     * either side, its place and the total. One the filters do not keep, or the caller's reach does not hold,
     * keeps its place by its name and is not in the list.
     *
     * @param  ToolListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @param  Tool  $tool  The tool.
     * @return Neighbors<Tool>
     */
    public function neighbors(ToolListFilters $filters, Caller $caller, Tool $tool): Neighbors
    {
        /** @var Builder<Model> $stepped The pager takes any model's query. */
        $stepped = $this->query($filters, $caller);

        /** @var Neighbors<Tool> */
        return $this->pager->neighbors($stepped, $tool);
    }

    /**
     * The list as the caller is given it: the tools their reach holds, under the filters, by name and then by
     * row key.
     *
     * @param  ToolListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @return Builder<Tool>
     */
    private function query(ToolListFilters $filters, Caller $caller): Builder
    {
        $within = $this->limits->listLimitedRecordIds($caller, Permission::AccessToolView, HoldingLimitType::Area);
        $area = $filters->areaId === null ? null : $this->areas->record($filters->areaId);
        $query = $this->tools->listQuery(
            $within === null ? null : $this->areas->keysWithin($within),
            $area === null ? null : $this->areas->keysWithin([$area->public_id]),
            $filters->inService,
            $filters->retired,
        );
        if ($filters->areaId !== null && $area === null) {
            $query->whereRaw('false');
        }

        return $query;
    }
}
