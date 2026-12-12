<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Services\Items\Items;
use App\Services\Items\ItemUnits;
use App\Support\Items\ItemPriceInput;
use App\Support\Items\NewItem;
use App\Support\Refusal;

/**
 * Items, their prices and their units for tests (docs/codingStandards.md, Tests), built through
 * the items part's items as an operation would build them, never by writing rows.
 *
 * Every item's name and every unit's number carries a random tail of sixteen hex digits, so what one test
 * makes never meets what another made in the database a run shares; a unit's number stays within the twenty
 * characters a number may have. The caller sets who is acting and the organization's currency, which every
 * price is in.
 */
final readonly class ItemFixture
{
    /**
     * @param  Items  $items  The items.
     * @param  ItemUnits  $units  The units.
     * @param  RandomSource  $random  The tail of every name and number.
     */
    public function __construct(
        private Items $items,
        private ItemUnits $units,
        private RandomSource $random,
    ) {}

    /**
     * An item offered by the year, and by the month where a monthly price is given.
     *
     * @param  int  $yearly  The price of a year, in minor units.
     * @param  ?int  $monthly  The price of a month; null for no monthly term.
     * @param  bool  $numbered  Whether it hands out numbered units.
     * @param  ItemTakenBy  $takenBy  Who may take it.
     * @param  ?string  $taxClassKey  The tax class its lines are set apart in, through the tax table on a
     *                                sample accountant's advice; null for its type's.
     */
    public function item(int $yearly = 6000, ?int $monthly = null, bool $numbered = true, ItemTakenBy $takenBy = ItemTakenBy::MembersInGoodStanding, ?string $taxClassKey = null): Item
    {
        $terms = [new ItemPriceInput(ItemPriceTerm::Yearly, $yearly)];
        if ($monthly !== null) {
            array_unshift($terms, new ItemPriceInput(ItemPriceTerm::Monthly, $monthly));
        }

        $item = $this->accepted($this->items->create(new NewItem('Sample service '.bin2hex($this->random->bytes(8)), $terms, $numbered, $takenBy, 1_209_600, true, 30)));

        return $taxClassKey === null ? $item : $this->accepted($this->items->setTaxClass($item, $taxClassKey, PricingFixture::ADVICE));
    }

    /**
     * An item offered by the month alone, to members in good standing, with one numbered unit, free, as a
     * member buys it in the Store, with its name.
     *
     * @param  int  $monthly  The price of a month, in minor units.
     * @return array{item: Item, name: string}
     */
    public function monthlyWithAUnit(int $monthly = 500): array
    {
        $terms = [new ItemPriceInput(ItemPriceTerm::Monthly, $monthly)];
        $item = $this->accepted($this->items->create(new NewItem('Sample service '.bin2hex($this->random->bytes(8)), $terms, true, ItemTakenBy::MembersInGoodStanding, 1_209_600, true, 30)));
        $this->unit($item);

        return ['item' => $item, 'name' => $item->name];
    }

    /**
     * An item that is no donation, with no numbered units, sold once at the price given, and by the month
     * too where a monthly price is given.
     *
     * @param  int  $once  Its price paid once, in minor units.
     * @param  ?int  $monthly  Its monthly price; null for none.
     * @param  ItemTakenBy  $takenBy  Who may buy it.
     * @param  ?string  $taxClassKey  The tax class its lines are set apart in; null for none.
     */
    public function soldOnce(int $once = 2500, ?int $monthly = null, ItemTakenBy $takenBy = ItemTakenBy::MembersInGoodStanding, ?string $taxClassKey = null): Item
    {
        $terms = [new ItemPriceInput(ItemPriceTerm::Once, $once)];
        if ($monthly !== null) {
            $terms[] = new ItemPriceInput(ItemPriceTerm::Monthly, $monthly);
        }
        $item = $this->accepted($this->items->create(new NewItem('Sample item '.bin2hex($this->random->bytes(8)), $terms, false, $takenBy, 0, true, 30)));

        return $taxClassKey === null ? $item : $this->accepted($this->items->setTaxClass($item, $taxClassKey, PricingFixture::ADVICE));
    }

    /**
     * A donation, given once and monthly at the amounts given, a null amount being the giver's choice.
     *
     * @param  ?int  $once  The amount given once; null for the giver's choice.
     * @param  ?int  $monthly  The amount given monthly; null for the giver's choice.
     * @param  ItemTakenBy  $takenBy  Who may give it.
     * @param  bool  $offersOnce  Whether it is given once at all.
     * @param  list<int>  $moreOnce  More amounts given once, each a price of its own after the first.
     */
    public function donation(?int $once = null, ?int $monthly = null, ItemTakenBy $takenBy = ItemTakenBy::Anyone, bool $offersOnce = true, array $moreOnce = []): Item
    {
        $prices = [new ItemPriceInput(ItemPriceTerm::Monthly, $monthly)];
        if ($offersOnce) {
            array_unshift($prices, new ItemPriceInput(ItemPriceTerm::Once, $once), ...array_map(static fn (int $amount): ItemPriceInput => new ItemPriceInput(ItemPriceTerm::Once, $amount), $moreOnce));
        }

        return $this->accepted($this->items->create(new NewItem('Sample donation '.bin2hex($this->random->bytes(8)), $prices, false, $takenBy, 1_209_600, true, 30, 'Toward the space.', true)));
    }

    /**
     * A unit added to an item.
     *
     * @param  Item  $item  The item, one that hands out numbered units.
     * @param  ?string  $number  Its number; a random one when null.
     */
    public function unit(Item $item, ?string $number = null): ItemUnit
    {
        return $this->accepted($this->units->add($item, $number ?? 'U-'.bin2hex($this->random->bytes(8)), 'The sample rack'));
    }

    /**
     * A price an item is offered at.
     *
     * @param  Item  $item  The item.
     * @param  PlanTerm|ItemPriceTerm  $length  The price's term.
     *
     * @throws \LogicException When the item has no price of that term.
     */
    public function term(Item $item, PlanTerm|ItemPriceTerm $length): ItemPrice
    {
        foreach ($this->items->termsOf([$item])[$item->id] as $term) {
            if ($term->term->value === $length->value) {
                return $term;
            }
        }
        throw new \LogicException("The item has no {$length->value} price.");
    }

    /**
     * The record an item answered, where it did not refuse.
     *
     * @template TRecord of object
     *
     * @param  TRecord|Refusal  $result  The answer.
     * @return TRecord
     *
     * @throws \LogicException When the answer is a refusal.
     */
    private function accepted(object $result): object
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("The fixture was refused: {$result->code->value}, {$result->devMessage}");
        }

        return $result;
    }
}
