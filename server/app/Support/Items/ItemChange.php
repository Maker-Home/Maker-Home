<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\ItemTakenBy;

/**
 * A change to an item (docs/design.md SVC-1, SVC-3, D307): each fact given is set and each left null is
 * kept; a description is set or cleared only where it is given. Whether it hands out numbered units and
 * whether it is a donation are never changed, and its tax class is set by the tax table alone (PAY-67,
 * PAY-72).
 */
final readonly class ItemChange
{
    /**
     * @param  ?string  $name  A new name; null to keep it.
     * @param  ?list<ItemPriceInput>  $terms  The prices it is offered at from now, every other price taken
     *                                        off; null to keep them.
     * @param  ?ItemTakenBy  $takenBy  Who may take it; null to keep it.
     * @param  ?int  $gracePeriodSeconds  Its grace; null to keep it.
     * @param  ?bool  $offered  Whether it may be taken; null to keep it.
     * @param  bool  $describes  Whether the description is given, to be set or cleared.
     * @param  ?string  $description  The description given; null to clear it, where it is given.
     * @param  ?list<string>  $pictureIds  Its pictures' ids, every one, in the order to show; null to keep
     *                                     the order.
     * @param  ?list<IncludedUnitInput>  $includedUnits  The units of it included without charge from now,
     *                                                   whole; null to keep them (SVC-11).
     * @param  ?bool  $shownInStore  Whether the Store shows it; null to keep it (SVC-13).
     * @param  ?int  $clearDays  How many days the holder of a unit has to clear it; null to keep it (SVC-15).
     */
    public function __construct(
        public ?string $name = null,
        public ?array $terms = null,
        public ?ItemTakenBy $takenBy = null,
        public ?int $gracePeriodSeconds = null,
        public ?bool $offered = null,
        public bool $describes = false,
        public ?string $description = null,
        public ?array $pictureIds = null,
        public ?array $includedUnits = null,
        public ?bool $shownInStore = null,
        public ?int $clearDays = null,
    ) {}
}
