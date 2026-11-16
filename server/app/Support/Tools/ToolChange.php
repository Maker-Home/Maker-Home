<?php

declare(strict_types=1);

namespace App\Support\Tools;

use App\Models\Areas\Area;

/**
 * What a general change of a tool changes (docs/design.md ACC-29, D284): its name, where one is given,
 * and its area, only where the change names it, to an area or to none.
 */
final readonly class ToolChange
{
    /**
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changesArea  Whether the area changes.
     * @param  ?Area  $area  The new area, not retired and locked; null for none, read only where it changes.
     */
    public function __construct(
        public ?string $name,
        public bool $changesArea,
        public ?Area $area,
    ) {}
}
