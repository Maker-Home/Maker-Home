<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Areas\AccessArea;
use App\Http\Resources\Hardware\Hardware as HardwareAnswer;
use App\Http\Resources\Tools\Tool as ToolAnswer;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Services\Hardware\HardwareAnswers;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChain;
use Illuminate\Database\Eloquent\Collection;

/**
 * The answers for tools and areas (docs/design.md ACC-29, ACC-12, R585, D285): the one place a tool's or
 * an area's answer is put together, each fact read once for all the records of an answer, so a page of
 * them costs the same few statements as one, and an area four levels deep the same as one at the top.
 * What an area takes from above, its address and a mark, is read from the areas above it, read in one
 * statement for the whole page.
 *
 * A read carries the hardware located at the record, each piece whole as its own read gives it, by name,
 * the most {@see MOST_HARDWARE} that may be located there, and retired pieces left out. It is given only
 * to a caller who may see hardware at that record, and is left out for anyone else. A row of a list never
 * carries it.
 */
final readonly class PlaceAnswers
{
    /** The most pieces of hardware located at one tool or one area (R605). */
    public const int MOST_HARDWARE = 8;

    /**
     * @param  HardwareAnswers  $hardware  The answer for each piece located there.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the hardware there.
     */
    public function __construct(
        private HardwareAnswers $hardware,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The read of one tool, with the hardware located at it where the caller may see it.
     *
     * @param  Tool  $tool  The tool, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function tool(Tool $tool, Caller $caller): ToolAnswer
    {
        $chain = $this->toolChains([$tool])[$tool->id];

        return ToolAnswer::of($tool, $chain, $this->located($caller, $tool, 'tool_id'));
    }

    /**
     * The rows of some tools, in their order.
     *
     * @param  list<Tool>  $tools  The tools, saved.
     * @return list<ToolAnswer>
     */
    public function toolRows(array $tools): array
    {
        $chains = $this->toolChains($tools);

        return array_map(static fn (Tool $tool): ToolAnswer => ToolAnswer::of($tool, $chains[$tool->id], null), $tools);
    }

    /**
     * The read of one area, with the hardware located at it where the caller may see it.
     *
     * @param  Area  $area  The area, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function area(Area $area, Caller $caller): AccessArea
    {
        $chain = AreaChain::of($area, Area::above([$area]));
        $area->knowChain($chain);

        return AccessArea::of($chain, $this->located($caller, $area, 'area_id'));
    }

    /**
     * The rows of some areas, in their order.
     *
     * @param  list<Area>  $areas  The areas, saved.
     * @return list<AccessArea>
     */
    public function areaRows(array $areas): array
    {
        $above = Area::above($areas);

        return array_map(static fn (Area $area): AccessArea => AccessArea::of(AreaChain::of($area, $above), null), $areas);
    }

    /**
     * The chain of each tool's area, read in two statements for them all, and kept on each tool.
     *
     * @param  list<Tool>  $tools  The tools, saved.
     * @return array<int, AreaChain> By the tool's row key; empty for a tool in no area.
     */
    private function toolChains(array $tools): array
    {
        (new Collection($tools))->load(['area']);
        $areas = [];
        foreach ($tools as $tool) {
            if ($tool->area_id !== null && $tool->area !== null) {
                $areas[] = $tool->area;
            }
        }
        $above = Area::above($areas);
        $chains = [];
        foreach ($tools as $tool) {
            $chains[$tool->id] = $tool->area_id !== null && $tool->area !== null ? AreaChain::of($tool->area, $above) : new AreaChain([]);
            if ($chains[$tool->id]->areas !== []) {
                $tool->knowChain($chains[$tool->id]);
            }
        }

        return $chains;
    }

    /**
     * The hardware located at a record, not retired, by name; null where the caller may not see
     * hardware there.
     *
     * @param  Caller  $caller  Who is asking.
     * @param  Tool|Area  $place  The tool or the area.
     * @param  string  $column  The hardware's column that names it.
     * @return ?list<HardwareAnswer>
     */
    private function located(Caller $caller, Tool|Area $place, string $column): ?array
    {
        if ($this->permissions->forRecord($caller, Permission::AccessHardwareView, $place) !== true) {
            return null;
        }
        $pieces = Hardware::query()->where($column, $place->id)->whereNull('retired_at')->orderBy('name')->orderBy('id')->limit(self::MOST_HARDWARE)->get()->all();

        return $this->hardware->of(array_values($pieces), $caller);
    }
}
