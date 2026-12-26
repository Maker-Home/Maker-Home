<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Contract\StringFormat;
use App\Enums\Items\UnitState;
use App\Http\Resources\Reference;
use App\Models\Items\ItemUnit as ItemUnitRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Items\UnitStateView;
use App\Support\PublicId;

/**
 * A numbered unit of an item, as the API gives it (SVC-1, SVC-12, SVC-14): its number,
 * where it is, where it stands today, the day it is to be cleared by where it is to be cleared, who holds it,
 * and whether it is retired. Who holds it is given only to a caller who may read the holding that holds it;
 * the holding itself is read with the unit's own read.
 */
#[Example(['id' => 'Bs5kD8tL', 'itemId' => 'Lt4wQ9zN', 'number' => '12', 'location' => 'Wood shop, east wall', 'state' => 'paid', 'clearBy' => null, 'retiredAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class ItemUnit
{
    /**
     * @param  PublicId  $id  The unit's id.
     * @param  string  $itemId  The id of its item.
     * @param  string  $number  Its number, its own within the item among the units not retired,
     *                          compared without regard to case.
     * @param  string  $location  Where it is.
     * @param  UnitState  $state  Where it stands today: paid, overdue or to be cleared as its holding stands;
     *                            offered, kept for a live offer of the item's waitlist, the first free units
     *                            in the list's order one for each offer, since an offer names no unit; free;
     *                            or out of use, once retired.
     * @param  ?string  $clearBy  The day it is to be cleared by: its item's days to clear after the first day
     *                            its holding stood expired or ended. Null unless it is to be cleared.
     * @param  ?Reference  $holder  Who holds it; null where nobody does, or the caller may not read the holding
     *                              that holds it.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is in use.
     * @param  \DateTimeInterface  $createdAt  When it was added.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $itemId,
        public string $number,
        public string $location,
        #[Derived] public UnitState $state,
        #[Derived] #[Format(StringFormat::Date)] public ?string $clearBy,
        #[Derived] #[References('person')] public ?Reference $holder,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a unit.
     *
     * @param  ItemUnitRecord  $unit  The unit, saved.
     * @param  string  $itemId  The public id of its item.
     * @param  UnitStateView  $state  Where it stands today.
     * @param  ?Reference  $holder  Who holds it, as this caller is given it.
     */
    public static function of(ItemUnitRecord $unit, string $itemId, UnitStateView $state, ?Reference $holder): self
    {
        return new self($unit->publicId(), $itemId, $unit->number, $unit->location, $state->state, $state->clearBy, $holder, $unit->retired_at, $unit->created_at, $unit->updated_at);
    }
}
