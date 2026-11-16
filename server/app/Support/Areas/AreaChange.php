<?php

declare(strict_types=1);

namespace App\Support\Areas;

use App\Models\Shops\Shop;

/**
 * What a general change of an area changes (docs/design.md ACC-29): its name and whether it is an outside
 * door, each where one is given, and its shop only where the change names it, to a shop or to none.
 */
final readonly class AreaChange
{
    /**
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changesShop  Whether the shop changes.
     * @param  ?Shop  $shop  The new shop, not retired and locked; null for none, read only where it changes.
     * @param  ?bool  $outsideDoor  Whether it is now an outside door; null to keep it.
     */
    public function __construct(
        public ?string $name,
        public bool $changesShop,
        public ?Shop $shop,
        public ?bool $outsideDoor,
    ) {}
}
