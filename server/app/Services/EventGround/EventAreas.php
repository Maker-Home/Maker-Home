<?php

declare(strict_types=1);

namespace App\Services\EventGround;

use App\Contracts\EventGround\AreaBook;
use App\Models\Areas\Area;
use App\Support\Areas\AreaChain;
use App\Support\EventGround\AreaFacts;

/**
 * The areas events are held in, as the events part reads them (docs/design.md EVT-25, ACC-29, D305): any
 * area, retired or not, found by its public id or its row, with the address in force there, which is its
 * own or the nearest one above that has one, read as the area's own read works it out. Areas are made,
 * changed and retired by the areas part alone; nothing here writes one.
 */
final readonly class EventAreas implements AreaBook
{
    /**
     * An area by its public id, retired or not, with no address read.
     *
     * @param  string  $areaId  The public id as it arrived.
     */
    #[\Override]
    public function find(string $areaId): ?AreaFacts
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $areaId) !== 1) {
            return null;
        }
        $area = Area::query()->where('public_id', $areaId)->first();

        return $area === null ? null : new AreaFacts($area->id, $area->public_id, $area->name, $area->retired_at !== null, null);
    }

    /**
     * The areas of some row keys, retired ones included, each with its address, read in two statements
     * however deep they sit.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, AreaFacts> By row key, lowest first; a key that names no area is left out.
     */
    #[\Override]
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        /** @var list<Area> $areas */
        $areas = array_values(Area::query()->whereIn('id', array_values(array_unique($keys)))->orderBy('id')->get()->all());
        $above = Area::above($areas);
        $found = [];
        foreach ($areas as $area) {
            $holder = AreaChain::of($area, $above)->addressHolder();
            $found[$area->id] = new AreaFacts($area->id, $area->public_id, $area->name, $area->retired_at !== null, $holder?->ownAddress());
        }

        return $found;
    }

    /**
     * Take an area's row for update until the caller's transaction ends.
     *
     * @param  int  $key  The area's row key.
     */
    #[\Override]
    public function hold(int $key): bool
    {
        return Area::query()->whereKey($key)->lockForUpdate()->first(['id']) !== null;
    }
}
