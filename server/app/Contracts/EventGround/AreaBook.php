<?php

declare(strict_types=1);

namespace App\Contracts\EventGround;

use App\Support\EventGround\AreaFacts;

/**
 * How the events part reads the area an event is held in (docs/design.md EVT-25, ACC-29, D305): by its
 * public id, or by the row keys events hold, and the hold a save takes on an area while it checks for a
 * clash. Each read answers a retired area too, since an event that names one keeps it.
 */
interface AreaBook
{
    /**
     * The area a public id names, retired or not.
     *
     * @param  string  $areaId  The area's public id.
     * @return ?AreaFacts The area, with `retired` true where it is retired, or null where the id names no area.
     */
    public function find(string $areaId): ?AreaFacts;

    /**
     * The areas that row keys name, retired ones included, each with the address in force there. A key
     * that names no area is not among them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, AreaFacts> Each area by its row key.
     */
    public function byKeys(array $keys): array;

    /**
     * Take an area's row for update until the caller's transaction ends, so that of two saves that check
     * the area at once, one waits for the other and then sees it.
     *
     * @param  int  $key  The area's row key.
     * @return bool False where the key names no area.
     */
    public function hold(int $key): bool;
}
