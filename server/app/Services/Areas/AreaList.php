<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Contracts\Permissions\LimitedAuthorization;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The list of areas as a caller is given it (docs/design.md ACC-29, ACC-12, PRM-5, ADM-1): one page of it,
 * and an area's place in it, both read from one query ({@see query()}), which holds the list's sight and its
 * filters and nowhere else. A caller who holds `access.area.view` for every record is given every area,
 * those not retired unless the retired ones alone are asked; a caller whose holding is limited to areas is given their areas and every area
 * inside them alone, and nothing where their roles' powers are not live. Asked for the areas the caller may
 * manage, it keeps those alone, by the same reading of `access.area.edit`. Each filter narrows that reach and
 * never widens it, and a filter that names an area that does not exist keeps nothing.
 */
final readonly class AreaList
{
    /**
     * @param  Areas  $areas  The areas' query, an area a filter names, and the areas a limited caller reaches.
     * @param  LimitedAuthorization  $limits  Which areas a limited caller's holdings name.
     * @param  CursorPager  $pager  The page, and the neighbors.
     */
    public function __construct(
        private Areas $areas,
        private LimitedAuthorization $limits,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the list as the caller is given it.
     *
     * @param  PageRequest  $page  The page.
     * @param  AreaListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @return Page<Area>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, AreaListFilters $filters, Caller $caller): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->query($filters, $caller);

        /** @var Page<Area>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * An area's place in the list as {@see Page()} gives it to the caller, from the same query: the areas on
     * either side, its place and the total. One the filters do not keep, or the caller's reach does not hold,
     * keeps its place by its name and is not in the list.
     *
     * @param  AreaListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @param  Area  $area  The area.
     * @return Neighbors<Area>
     */
    public function neighbors(AreaListFilters $filters, Caller $caller, Area $area): Neighbors
    {
        /** @var Builder<Model> $stepped The pager takes any model's query. */
        $stepped = $this->query($filters, $caller);

        /** @var Neighbors<Area> */
        return $this->pager->neighbors($stepped, $area);
    }

    /**
     * The list as the caller is given it: the areas their reach holds, under the filters, by name and then by
     * row key.
     *
     * @param  AreaListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @return Builder<Area>
     */
    private function query(AreaListFilters $filters, Caller $caller): Builder
    {
        $within = $this->limits->listLimitedRecordIds($caller, Permission::AccessAreaView, HoldingLimitType::Area);
        $keys = $within === null ? null : $this->areas->keysWithin($within);
        if ($filters->manageable) {
            $managed = $this->limits->listLimitedRecordIds($caller, Permission::AccessAreaEdit, HoldingLimitType::Area);
            if ($managed !== null) {
                $managedKeys = $this->areas->keysWithin($managed);
                $keys = $keys === null ? $managedKeys : array_values(array_intersect($keys, $managedKeys));
            }
        }
        $parent = $filters->parentId === null ? null : $this->areas->record($filters->parentId);
        $query = $this->areas->listQuery($keys, $parent, $filters->inService, $filters->retired);
        if ($filters->parentId !== null && $parent === null) {
            $query->whereRaw('false');
        }

        return $query;
    }
}
