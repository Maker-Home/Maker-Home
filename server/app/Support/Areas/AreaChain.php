<?php

declare(strict_types=1);

namespace App\Support\Areas;

use App\Models\Areas\Area;
use App\Models\Tools\Tool;

/**
 * An area and every area above it, nearest first (docs/design.md D285, ACC-29, ACC-12): what an area
 * takes from above is read here. An address left empty is the nearest one above that has one, and the
 * mark in force is the nearest from the area upward. Nothing is copied down: each is worked out when
 * asked (P6).
 */
final readonly class AreaChain
{
    /**
     * @param  list<Area>  $areas  The area first, then the area it sits inside, and so on to the top.
     */
    public function __construct(public array $areas) {}

    /**
     * The chain of an area, from the areas above that were read already.
     *
     * @param  Area  $area  The area.
     * @param  array<int, Area>  $above  Every area above it, by row key, as {@see Area::above()} reads them.
     */
    public static function of(Area $area, array $above): self
    {
        $chain = [$area];
        $parent = $area->parent_id;
        while ($parent !== null && isset($above[$parent]) && count($chain) < Area::MOST_LEVELS) {
            $chain[] = $above[$parent];
            $parent = $above[$parent]->parent_id;
        }

        return new self($chain);
    }

    /**
     * The area it sits inside; null at the top.
     */
    public function parent(): ?Area
    {
        return $this->areas[1] ?? null;
    }

    /**
     * The nearest area of the chain with an address of its own; null where none has one.
     */
    public function addressHolder(): ?Area
    {
        foreach ($this->areas as $area) {
            if ($area->ownAddress() !== null) {
                return $area;
            }
        }

        return null;
    }

    /**
     * The nearest area of the chain that is marked out of service; null where none is.
     */
    public function markHolder(): ?Area
    {
        foreach ($this->areas as $area) {
            if (! $area->inService()) {
                return $area;
            }
        }

        return null;
    }

    /**
     * The mark in force at a tool or an area: its own, otherwise the nearest of the chain above it.
     *
     * @param  Tool|Area  $place  The place, whose chain this is: the area itself, or the tool's area.
     * @return Tool|Area|null The place or the area whose mark it is; null where it is in service.
     */
    public function markAt(Tool|Area $place): Tool|Area|null
    {
        return $place->inService() ? $this->markHolder() : $place;
    }

    /**
     * The public ids of the chain, nearest first.
     *
     * @return list<string>
     */
    public function publicIds(): array
    {
        return array_map(static fn (Area $area): string => $area->public_id, $this->areas);
    }
}
