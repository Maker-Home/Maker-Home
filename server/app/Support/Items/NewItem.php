<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\ItemTakenBy;

/**
 * The facts of an item to be made (docs/design.md D307, SVC-1, SVC-3, PAY-18). It is made in the class
 * of its type of line; the tax table sets an item that is no donation apart in another (PAY-67).
 */
final readonly class NewItem
{
    /**
     * @param  string  $name  What it is called.
     * @param  list<ItemPriceInput>  $terms  The prices it is offered at, a term more than once at different amounts.
     * @param  bool  $numbered  Whether it hands out numbered units, so that it is limited to them.
     * @param  ItemTakenBy  $takenBy  Who may take it.
     * @param  int  $gracePeriodSeconds  How long past the last paid day a holding of it is in grace.
     * @param  bool  $offered  Whether it may be taken once it is made.
     * @param  int  $clearDays  How many days the holder of a unit has to clear it once the holding ends or expires (SVC-15).
     * @param  ?string  $description  What it is; null for none.
     * @param  bool  $donation  Whether it is a donation.
     * @param  list<IncludedUnitInput>  $includedUnits  The units of it included without charge, by plan (SVC-11).
     * @param  bool  $shownInStore  Whether the Store shows it (SVC-13).
     */
    public function __construct(
        public string $name,
        public array $terms,
        public bool $numbered,
        public ItemTakenBy $takenBy,
        public int $gracePeriodSeconds,
        public bool $offered,
        public int $clearDays,
        public ?string $description = null,
        public bool $donation = false,
        public array $includedUnits = [],
        public bool $shownInStore = true,
    ) {}
}
