<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;

/**
 * A role's level in each area (docs/design.md PRM-2, PRM-3, D58): one level for every area, never fewer.
 */
final readonly class AreaLevels
{
    /** @var array<string, Level> Area value to its level, in the catalogue's order of areas. */
    private array $levels;

    /**
     * @param  array<string, Level>  $levels  Area value to its level, one for every area.
     *
     * @throws \InvalidArgumentException When an area is missing or a key is not an area.
     */
    public function __construct(array $levels)
    {
        $ordered = [];
        foreach (Area::cases() as $area) {
            if (! isset($levels[$area->value])) {
                throw new \InvalidArgumentException("A role has a level in every area, and {$area->value} has none.");
            }
            $ordered[$area->value] = $levels[$area->value];
        }
        if (count($levels) !== count($ordered)) {
            throw new \InvalidArgumentException('A role has a level in the areas of the catalogue and no others.');
        }
        $this->levels = $ordered;
    }

    /**
     * The same level in every area.
     *
     * @param  Level  $level  The level.
     */
    public static function everywhere(Level $level): self
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $level;
        }

        return new self($levels);
    }

    /**
     * The level in one area.
     *
     * @param  Area  $area  The area.
     */
    public function of(Area $area): Level
    {
        return $this->levels[$area->value];
    }

    /**
     * Every area's level, by area value, in the catalogue's order of areas.
     *
     * @return array<string, Level>
     */
    public function all(): array
    {
        return $this->levels;
    }
}
