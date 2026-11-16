<?php

declare(strict_types=1);

namespace App\Support\Tools;

use App\Models\Areas\Area;
use App\Models\Shops\Shop;

/**
 * What a general change of a tool changes (docs/design.md ACC-29): its name, where one is given, and its
 * shop and its area, each only where the change names it, to a record or to none.
 */
final readonly class ToolChange
{
    /**
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changesShop  Whether the shop changes.
     * @param  ?Shop  $shop  The new shop, not retired and locked; null for none, read only where it changes.
     * @param  bool  $changesArea  Whether the area changes.
     * @param  ?Area  $area  The new area, not retired and locked; null for none, read only where it changes.
     */
    public function __construct(
        public ?string $name,
        public bool $changesShop,
        public ?Shop $shop,
        public bool $changesArea,
        public ?Area $area,
    ) {}
}
