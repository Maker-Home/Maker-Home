<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

use App\Models\Items\ItemUnit;
use App\Support\PublicId;

/**
 * The unit a holding of an extra item hands out, as a holding names it (docs/design.md SVC-2, SVC-12):
 * its id, its number and where it is.
 */
final readonly class RecurringItemUnit
{
    /**
     * @param  PublicId  $id  The unit's id.
     * @param  string  $number  Its number.
     * @param  string  $location  Where it is.
     */
    public function __construct(
        public PublicId $id,
        public string $number,
        public string $location,
    ) {}

    /**
     * The answer for a unit.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public static function of(ItemUnit $unit): self
    {
        return new self($unit->publicId(), $unit->number, $unit->location);
    }
}
