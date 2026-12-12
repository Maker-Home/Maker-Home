<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Models\People\Person;
use App\Support\Memberships\Money;

/**
 * A recurring item read whole (docs/design.md SVC-4, SVC-8, SVC-12, POR-20, PAY-18): the recurring item
 * with its item, its price, its unit, its holder and its payer, the facts it stands on and, where its unit
 * was found empty, that confirming, as one answer reads them together. Its amount and its type of line are
 * derived here (P6).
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
     * @param  RecurringItemDetails  $details  What it stands on.
     * @param  ?UnitRelease  $release  The confirming that its unit was found empty; null while it was not.
     */
    public function __construct(
        public RecurringItem $holding,
        public Item $item,
        public ItemPrice $term,
        public ?ItemUnit $unit,
        public Person $holder,
        public Person $payer,
        public RecurringItemDetails $details,
        public ?UnitRelease $release,
    ) {}

    /**
     * Where it stands on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function stateOn(string $day): RecurringItemState
    {
        return $this->details->stateOn($day);
    }

    /**
     * What it is, for the payer's statement and the account page: the item, by the month or the year.
     */
    public function words(): string
    {
        return ItemLineWords::of($this->item, $this->term->term, $this->unit?->number);
    }

    /**
     * What each term of it costs: the amount the giver chose, or its price as it stands.
     *
     * @throws \LogicException When neither is there, which a take never leaves.
     */
    public function amount(): Money
    {
        $price = $this->term->price();
        if ($this->holding->amount !== null) {
            return new Money($this->holding->amount, $this->term->price_currency);
        }

        return $price ?? throw new \LogicException('A recurring item with no amount of its own is at a price with an amount.');
    }

    /**
     * The type of each of its lines: `donation` for a donation, `itemTerm` for any other.
     */
    public function lineType(): InvoiceLineType
    {
        return ItemLineWords::typeOf($this->item, $this->term->term);
    }
}
