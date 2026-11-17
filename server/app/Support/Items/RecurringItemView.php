<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Models\People\Person;

/**
 * A holding of an extra item read whole (docs/design.md SVC-4, SVC-8, SVC-12): the holding with its
 * item, its term, its unit, its holder and its payer, the facts it stands on and, where its unit was
 * found empty, that confirming, as one answer reads them together.
 */
final readonly class RecurringItemView
{
    /**
     * @param  RecurringItem  $holding  The holding.
     * @param  Item  $item  Its item.
     * @param  ItemPrice  $term  The term it is billed on.
     * @param  ?ItemUnit  $unit  The unit it hands out; null for none.
     * @param  Person  $holder  Who holds it.
     * @param  Person  $payer  Who pays for it.
     * @param  RecurringItemFacts  $facts  What it stands on.
     * @param  ?UnitRelease  $release  The confirming that its unit was found empty; null while it was not.
     */
    public function __construct(
        public RecurringItem $holding,
        public Item $item,
        public ItemPrice $term,
        public ?ItemUnit $unit,
        public Person $holder,
        public Person $payer,
        public RecurringItemFacts $facts,
        public ?UnitRelease $release,
    ) {}

    /**
     * Where it stands on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function stateOn(string $day): RecurringItemState
    {
        return $this->facts->stateOn($day);
    }

    /**
     * What it is, for the payer's statement and the account page: the item, by the month or the year.
     */
    public function words(): string
    {
        return $this->item->name.($this->term->term === PlanTerm::Monthly ? ', by the month' : ', by the year').($this->unit === null ? '' : ', unit '.$this->unit->number);
    }
}
