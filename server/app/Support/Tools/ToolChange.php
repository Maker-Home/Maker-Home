<?php

declare(strict_types=1);

namespace App\Support\Tools;

use App\Enums\Access\ToolSessionMode;
use App\Models\Areas\Area;

/**
 * What a general change of a tool changes (docs/design.md ACC-29, D284, ACC-9): its name, where one is
 * given, its area, only where the change names it, to an area or to none, and how its sessions run and for
 * how long, each where given.
 */
final readonly class ToolChange
{
    /**
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changesArea  Whether the area changes.
     * @param  ?Area  $area  The new area, not retired and locked; null for none, read only where it changes.
     * @param  ?ToolSessionMode  $sessionMode  How its sessions now run; null to keep it.
     * @param  ?int  $sessionSeconds  How long a session now runs, 60 to 86400 seconds; null to keep it.
     */
    public function __construct(
        public ?string $name,
        public bool $changesArea,
        public ?Area $area,
        public ?ToolSessionMode $sessionMode = null,
        public ?int $sessionSeconds = null,
    ) {}
}
