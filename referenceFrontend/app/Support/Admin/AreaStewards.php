<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * Who looks after each area (docs/design.md D126, D284, D285): the people who hold a role limited to it,
 * as the API lists the holders of the permission to manage areas. Nothing is kept on the area itself. An
 * area with none of its own is looked after by the stewards of the nearest area above that has some, and
 * one with none anywhere above by a system admin alone.
 */
final readonly class AreaStewards
{
    /**
     * @param  array<string, list<string>>  $names  The names of each area's own stewards, by the area's id.
     */
    public function __construct(public array $names) {}

    /**
     * Whether any area has a steward of its own.
     */
    public function any(): bool
    {
        foreach ($this->names as $names) {
            if ($names !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stewards of an area: its own, otherwise those of the nearest area above with some.
     *
     * @param  PlaceShown  $area  The area.
     * @param  AreaTree  $tree  Every area the page has, to walk up from it.
     * @return array{names: list<string>, from: ?string} The names, by name, and the name of the area above they are taken from; no names where none is above.
     */
    public function of(PlaceShown $area, AreaTree $tree): array
    {
        $at = $area;
        $steps = 0;
        while ($at !== null && $steps < 8) {
            $names = $this->names[$at->id] ?? [];
            if ($names !== []) {
                sort($names);

                return ['names' => $names, 'from' => $at === $area ? null : $at->name];
            }
            $parent = $at->area?->id;
            $at = $parent === null ? null : $tree->find($parent);
            $steps++;
        }

        return ['names' => [], 'from' => null];
    }
}
