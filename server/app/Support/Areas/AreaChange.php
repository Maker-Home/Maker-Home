<?php

declare(strict_types=1);

namespace App\Support\Areas;

use App\Models\Areas\Area;
use App\Support\People\PostalAddress;

/**
 * What a general change of an area changes (docs/design.md ACC-29, D285): its name, where one is given,
 * the area it is inside, only where the change names it, to an area or to the top, and its own address,
 * only where the change names it, to an address or to none.
 */
final readonly class AreaChange
{
    /**
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  bool  $changesParent  Whether the area it is inside changes.
     * @param  ?Area  $parent  The new parent, not retired and locked; null for the top, read only where it changes.
     * @param  bool  $changesAddress  Whether its own address changes.
     * @param  ?PostalAddress  $address  The new address; null to clear it, read only where it changes.
     */
    public function __construct(
        public ?string $name,
        public bool $changesParent,
        public ?Area $parent,
        public bool $changesAddress,
        public ?PostalAddress $address,
    ) {}
}
