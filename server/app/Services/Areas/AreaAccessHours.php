<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Contracts\Access\AccessHours;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Support\Access\AreaHoursInForce;
use App\Support\Areas\AreaChain;

/**
 * The hours of each area of a place's chain, for the access decision (docs/design.md ACC-16, ACC-2 step 4),
 * read where they are kept ({@see AreaHours}) in one statement however deep the chain, and none for a tool
 * in no area. It decides nothing and keeps nothing (P6).
 */
final readonly class AreaAccessHours implements AccessHours
{
    /**
     * @param  AreaHours  $hours  The weekly hours of areas.
     */
    public function __construct(private AreaHours $hours) {}

    /**
     * The hours of each area of a place's chain that has hours, nearest first.
     *
     * @param  Tool|Area  $place  The tool or the area.
     * @param  ?AreaChain  $chain  The chain the asker read; null reads it.
     * @return list<AreaHoursInForce>
     */
    #[\Override]
    public function listHours(Tool|Area $place, ?AreaChain $chain = null): array
    {
        $chain ??= match (true) {
            $place instanceof Area => $place->chain(),
            $place->area_id === null || $place->area === null => new AreaChain([]),
            default => $place->area->chain(),
        };
        if ($chain->areas === []) {
            return [];
        }
        $hours = $this->hours->ofAreas(array_map(static fn (Area $area): int => $area->id, $chain->areas));
        $inForce = [];
        foreach ($chain->areas as $area) {
            if (isset($hours[$area->id]) && ! $hours[$area->id]->isEmpty()) {
                $inForce[] = new AreaHoursInForce($area, $hours[$area->id]);
            }
        }

        return $inForce;
    }
}
