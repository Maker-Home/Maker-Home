<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\ItemPriceTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Pricing\TaxClass;
use App\Services\Pricing\TaxTable;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\ItemChange;
use App\Support\Items\ItemPriceInput;
use App\Support\Items\NewItem;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The items of the Store (docs/design.md D307, POR-20, SVC-1, SVC-3, PAY-18, PAY-67): the one place an
 * item and the prices it is offered at are made, changed, found and listed. Who may make or change one is
 * the permission function's; each change is audited.
 *
 * An item is offered at one or more prices, each paid once, by the month or by the year, at an amount in
 * the organization's currency, which is the one currency every price is in, and never below nothing (the
 * plan's decision 3). A donation's price may have no amount, so the giver chooses it. A donation hands out
 * no numbered units. Any item without numbered units may be paid once, beside any recurring prices it has;
 * an item with numbered units is offered by the month or by the year, since a unit is held for a term.
 * An item may have several prices on one term, at different amounts, and at most one with no amount on a
 * term. A price is its term and its amount, and its amount is never changed in place. Setting the prices
 * sets them whole: a price whose term and amount are both given stays, with its id; one not given is taken
 * off and kept as not offered, since a recurring item or a paid line may name it; one that is new is made.
 * A recurring item standing at a price taken off goes on at that price's amount, so it is billed what it
 * was bought at, while a new buyer pays the price offered now. The tax
 * class an item's lines are set apart in is set apart from its other facts, through the tax table, under
 * the tax table's own permission and on advice where the class is taxed (PAY-72); a donation's lines are in
 * the class of the type `donation`, and are never set apart. A change takes the item's row for update, so
 * two changes of one item take turns.
 */
final readonly class Items
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency, which every price is in.
     * @param  TaxTable  $taxTable  Sets an item apart in a tax class.
     * @param  ItemPictures  $pictures  Puts an item's pictures in order.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private SettingsReader $settings,
        private TaxTable $taxTable,
        private ItemPictures $pictures,
    ) {}

    /**
     * Make an item with its prices.
     *
     * @param  NewItem  $item  Its facts.
     * @return Item|Refusal A refusal with code `malformed`: naming `numbered` for a donation that hands out
     *                      numbered units; naming `prices` for a price paid once on an item with numbered
     *                      units, one with no amount on an item that is no donation, or one given twice.
     */
    public function create(NewItem $item): Item|Refusal
    {
        if ($item->donation && $item->numbered) {
            return new Refusal(RefusalCode::Malformed, 'A donation hands out no numbered units.', 'An item with numbered units is no donation.', ['numbered' => 'A donation is not numbered.']);
        }
        $refusal = $this->pricesRefusal($item->donation, $item->numbered, $item->terms);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($item): Item {
            $record = new Item([
                'name' => $item->name,
                'description' => $item->description,
                'donation' => $item->donation,
                'numbered' => $item->numbered,
                'taken_by' => $item->takenBy,
                'grace_period_seconds' => $item->gracePeriodSeconds,
                'offered' => $item->offered,
            ]);
            $record->save();
            $this->setTerms($record, $item->terms);

            return $record;
        });
    }

    /**
     * Change an item: each fact given, and nothing else. A change that changes nothing writes nothing.
     *
     * @param  Item  $item  The item; it is given the stored values after the change.
     * @param  ItemChange  $change  What changes.
     * @return Item|Refusal A refusal with code `malformed` naming `prices` for a price paid once on an item
     *                      with numbered units, one with no amount on an item that is no donation, or one
     *                      given twice; naming `pictureIds` for a list that is not exactly the item's
     *                      pictures; and nothing changed.
     */
    public function change(Item $item, ItemChange $change): Item|Refusal
    {
        $refusal = $change->terms === null ? null : $this->pricesRefusal($item->donation, $item->numbered, $change->terms);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($item, $change): Item|Refusal {
            $stored = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $ordered = $change->pictureIds === null ? null : $this->pictures->order($stored, $change->pictureIds);
            if ($ordered !== null) {
                return $ordered;
            }
            $stored->fill(array_filter([
                'name' => $change->name,
                'taken_by' => $change->takenBy,
                'grace_period_seconds' => $change->gracePeriodSeconds,
                'offered' => $change->offered,
            ], static fn (mixed $value): bool => $value !== null));
            if ($change->describes) {
                $stored->description = $change->description;
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            if ($change->terms !== null) {
                $this->setTerms($stored, $change->terms);
            }
            $item->setRawAttributes($stored->getAttributes(), true);

            return $item;
        });
    }

    /**
     * Set an item's lines apart in a tax class, or put them back in the class of their type, on whose
     * advice, through the tax table's one function for it ({@see TaxTable::setApart()}): a taxed class
     * takes somebody's advice, which the item's row keeps. A change that changes nothing writes nothing.
     *
     * @param  Item  $item  The item; it is given the stored values after the change.
     * @param  ?string  $classKey  The class's key; null for the class of the type of line `itemTerm`.
     * @param  ?string  $advisedBy  On whose advice; null where nobody's was given.
     * @return Item|Refusal A refusal: `malformed` naming `taxClassKey` for a donation, whose lines are in
     *                      the class of the type `donation`; `unknownReference` naming `taxClassKey` for a
     *                      key no class has; `malformed` naming `advisedBy` for a taxed class with nobody's
     *                      advice.
     */
    public function setTaxClass(Item $item, ?string $classKey, ?string $advisedBy): Item|Refusal
    {
        if ($item->donation) {
            return new Refusal(RefusalCode::Malformed, 'A donation is not set apart in a tax class: its lines are in the class of donations.', 'The item is a donation, whose lines are in the class of the type donation.', ['taxClassKey' => 'Not for a donation.']);
        }

        return $this->taxTable->setApart($classKey, $advisedBy, static function (?TaxClass $class, ?string $advisedBy) use ($item): Item {
            $stored = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $stored->tax_class_key = $class?->key;
            $stored->tax_class_advised_by = $advisedBy;
            if ($stored->isDirty()) {
                $stored->save();
            }
            $item->setRawAttributes($stored->getAttributes(), true);

            return $item;
        });
    }

    /**
     * An item by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Item
    {
        return Item::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the items, the oldest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  bool  $offeredOnly  Whether only the items offered now are listed, or those not offered too.
     * @param  ?bool  $donation  Only donations where true, only items that are no donation where false;
     *                           null for both.
     * @return Page<Item>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, bool $offeredOnly, ?bool $donation = null): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Item::query()
            ->when($offeredOnly, static fn (Builder $offered): Builder => $offered->where('offered', true))
            ->when($donation !== null, static fn (Builder $kept): Builder => $kept->where('donation', $donation))
            ->orderBy('id');

        /** @var Page<Item>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The prices of each item, once before monthly before yearly, within a term the smaller amount first and
     * a price with no amount last, those taken off included.
     *
     * @param  list<Item>  $items  The items.
     * @return array<int, list<ItemPrice>> By the items' row keys; an item with no term has an empty list.
     */
    public function termsOf(array $items): array
    {
        $terms = [];
        foreach ($items as $item) {
            $terms[$item->id] = [];
        }
        if ($terms === []) {
            return [];
        }
        $rows = ItemPrice::query()->whereIn('item_id', array_keys($terms))->orderBy('id')->get()->all();
        usort($rows, static fn (ItemPrice $a, ItemPrice $b): int => [$a->item_id, self::termOrder($a->term), $a->price_amount === null, $a->price_amount ?? 0, $a->id]
            <=> [$b->item_id, self::termOrder($b->term), $b->price_amount === null, $b->price_amount ?? 0, $b->id]);
        foreach ($rows as $row) {
            $terms[$row->item_id][] = $row;
        }

        return $terms;
    }

    /**
     * A term by its public id, with its item, or null.
     *
     * @param  string  $publicId  The term's id as it arrived.
     * @return ?array{0: ItemPrice, 1: Item}
     */
    public function findTerm(string $publicId): ?array
    {
        $term = ItemPrice::query()->where('public_id', $publicId)->first();
        if ($term === null) {
            return null;
        }
        $item = Item::query()->whereKey($term->item_id)->firstOrFail();

        return [$term, $item];
    }

    /**
     * Set an item's prices whole, in the organization's currency: a price whose term and amount are both
     * given is offered, and keeps its row and id; one not given is taken off and kept; one that is new is
     * made. An amount is never changed in place, so a recurring item at a price taken off goes on at its
     * amount. A price that does not change is not written.
     *
     * @param  Item  $item  The item, saved.
     * @param  list<ItemPriceInput>  $terms  The prices it is offered at from now, none given twice.
     */
    private function setTerms(Item $item, array $terms): void
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $given = [];
        foreach ($terms as $term) {
            $given[self::priceKey($term->term, $term->amount)] = $term;
        }
        foreach (ItemPrice::query()->where('item_id', $item->id)->lockForUpdate()->orderBy('id')->get()->all() as $row) {
            $key = self::priceKey($row->term, $row->price_amount);
            $row->offered = isset($given[$key]);
            unset($given[$key]);
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($given as $price) {
            (new ItemPrice(['item_id' => $item->id, 'term' => $price->term, 'price_amount' => $price->amount, 'price_currency' => $currency, 'offered' => true]))->save();
        }
    }

    /**
     * What makes a price the one it is among an item's: its term and its amount.
     *
     * @param  ItemPriceTerm  $term  The term.
     * @param  ?int  $amount  The amount in minor units; null where the giver chooses it.
     */
    private static function priceKey(ItemPriceTerm $term, ?int $amount): string
    {
        return $term->value.':'.($amount === null ? 'any' : (string) $amount);
    }

    /**
     * The refusal of prices an item may not be offered at, if they are: a price paid once on an item with
     * numbered units, whose unit is held for a term; a price with no amount on an item that is no donation;
     * a price given twice, the same term at the same amount or with no amount.
     *
     * @param  bool  $donation  Whether the item is a donation.
     * @param  bool  $numbered  Whether the item hands out numbered units.
     * @param  list<ItemPriceInput>  $terms  The prices.
     */
    private function pricesRefusal(bool $donation, bool $numbered, array $terms): ?Refusal
    {
        $seen = [];
        foreach ($terms as $term) {
            $key = self::priceKey($term->term, $term->amount);
            if (isset($seen[$key])) {
                return new Refusal(RefusalCode::Malformed, $term->amount === null ? 'A term has Any amount once at most.' : 'Each amount is given once on a term.', 'Two prices have the same term and the same amount, or no amount.', ['prices' => 'Each price is given once.']);
            }
            $seen[$key] = true;
            if ($numbered && $term->term === ItemPriceTerm::Once) {
                return new Refusal(RefusalCode::Malformed, 'An item with numbered units is offered by the month or by the year.', 'A unit is held for a term, so an item with numbered units has no price paid once.', ['prices' => 'Monthly or yearly, for an item with numbered units.']);
            }
            if (! $donation && $term->amount === null) {
                return new Refusal(RefusalCode::Malformed, 'Give each price an amount. Only a donation leaves the amount to the giver.', 'A price with no amount is a donation\'s alone.', ['prices' => 'Each price has an amount.']);
            }
        }

        return null;
    }

    /**
     * Where a term stands among the prices: once first, then monthly.
     *
     * @param  ItemPriceTerm  $term  The term.
     */
    private static function termOrder(ItemPriceTerm $term): int
    {
        return (int) array_search($term, ItemPriceTerm::cases(), true);
    }
}
