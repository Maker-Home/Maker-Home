<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\Permissions\LimitedAuthorization;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Hardware\Hardware;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The list of hardware as a caller is given it (docs/design.md HW-5, PRM-5, ADM-1): one page of it, and a
 * piece's place in it, both read from one query ({@see query()}), which holds the list's sight and its
 * filters and nowhere else. A caller who holds `access.hardware.view` for every record is given every piece,
 * those located nowhere included, those not retired unless the retired ones alone are asked; a caller whose holding is limited to areas is given the
 * hardware of their areas and of every area inside them alone, and nothing where their roles' powers are not
 * live. Each filter narrows that reach and never widens it, and a filter that names an area, a tool or an
 * area that does not exist keeps nothing.
 */
final readonly class HardwareList
{
    /**
     * @param  HardwareService  $hardware  The hardware's query, by name and then by row key.
     * @param  Tools  $tools  A tool a filter names.
     * @param  Areas  $areas  An area a filter names, and the areas a limited caller reaches.
     * @param  LimitedAuthorization  $limits  Which areas a limited caller's holdings name.
     * @param  CursorPager  $pager  The page, and the neighbors.
     */
    public function __construct(
        private HardwareService $hardware,
        private Tools $tools,
        private Areas $areas,
        private LimitedAuthorization $limits,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the list as the caller is given it.
     *
     * @param  PageRequest  $page  The page.
     * @param  HardwareListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @return Page<Hardware>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, HardwareListFilters $filters, Caller $caller): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->query($filters, $caller);

        /** @var Page<Hardware>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * A piece's place in the list as {@see Page()} gives it to the caller, from the same query: the pieces on
     * either side, its place and the total. One the filters do not keep, or the caller's reach does not
     * hold, keeps its place by its name and is not in the list.
     *
     * @param  HardwareListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @param  Hardware  $piece  The piece.
     * @return Neighbors<Hardware>
     */
    public function neighbors(HardwareListFilters $filters, Caller $caller, Hardware $piece): Neighbors
    {
        /** @var Builder<Model> $stepped The pager takes any model's query. */
        $stepped = $this->query($filters, $caller);

        /** @var Neighbors<Hardware> */
        return $this->pager->neighbors($stepped, $piece);
    }

    /**
     * The list as the caller is given it: the pieces their reach holds, under the filters, by name and then
     * by row key.
     *
     * @param  HardwareListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @return Builder<Hardware>
     */
    private function query(HardwareListFilters $filters, Caller $caller): Builder
    {
        $within = $this->limits->listLimitedRecordIds($caller, Permission::AccessHardwareView, HoldingLimitType::Area);
        $area = $filters->areaId === null ? null : $this->areas->record($filters->areaId);
        $location = $filters->locationId === null ? null : ($this->tools->record($filters->locationId) ?? $this->areas->record($filters->locationId));
        $query = $this->hardware->listQuery($filters->type, $filters->states, $within === null ? null : $this->areas->keysWithin($within), $area === null ? null : $this->areas->keysWithin([$area->public_id]), $location, $filters->retired);
        if (($filters->areaId !== null && $area === null) || ($filters->locationId !== null && $location === null)) {
            $query->whereRaw('false');
        }

        return $query;
    }
}
