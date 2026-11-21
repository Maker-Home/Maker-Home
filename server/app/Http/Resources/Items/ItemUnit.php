<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Models\Items\ItemUnit as ItemUnitRecord;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A numbered unit of an extra item, as the API gives it (docs/design.md SVC-1, SVC-12): its number,
 * where it is, whether it is held and whether it is retired. A unit is free while it is neither. Who holds
 * it is read with the unit's holder, under the holdings' own operation.
 */
final readonly class ItemUnit
{
    /**
     * @param  PublicId  $id  The unit's id.
     * @param  string  $itemId  The id of its item.
     * @param  string  $number  Its number, its own within the item among the units not retired,
     *                          compared without regard to case.
     * @param  string  $location  Where it is.
     * @param  bool  $held  Whether it is held: taken by a holding and not yet found empty.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is in use.
     * @param  \DateTimeInterface  $createdAt  When it was added.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $itemId,
        public string $number,
        public string $location,
        #[Derived] public bool $held,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a unit.
     *
     * @param  ItemUnitRecord  $unit  The unit, saved.
     * @param  string  $itemId  The public id of its item.
     * @param  bool  $held  Whether it is held.
     */
    public static function of(ItemUnitRecord $unit, string $itemId, bool $held): self
    {
        return new self($unit->publicId(), $itemId, $unit->number, $unit->location, $held, $unit->retired_at, $unit->created_at, $unit->updated_at);
    }
}
