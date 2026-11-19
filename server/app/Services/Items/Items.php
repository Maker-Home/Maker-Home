<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\ItemPriceTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\ItemPrice;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Memberships\Plan;
use App\Models\Pricing\TaxClass;
use App\Services\Pricing\TaxTable;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\IncludedUnitInput;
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
 *
 * An item with numbered units may include a number of its units without charge with a plan, for the
 * membership on it as a whole (SVC-11, MEM-3): data on the item, as a price is, set whole, one row at most
 * for a plan among those offered. A row whose plan is sent again keeps its id, and one new is made. A row
 * left out is removed where no holding's term names it, and is otherwise kept, as no longer offered, as a
 * price taken off is kept, so the term still names the plan it was given under: it gives no room from
 * then on, and sending its plan again makes a new row. Lowering or taking out a row refuses nothing:
 * holdings given a term under it keep that term, and each is covered again, or not, on its next due day.
 */
final readonly class Items
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency, which every price is in.
     * @param  TaxTable  $taxTable  Sets an item apart in a tax class.
     * @param  ItemPictures  $pictures  Puts an item's pictures in order.
     * @param  IncludedUnitsTable  $includedUnits  Whether the included units are there yet.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private SettingsReader $settings,
        private TaxTable $taxTable,
        private ItemPictures $pictures,
        private IncludedUnitsTable $includedUnits,
    ) {}

    /**
     * Make an item with its prices.
     *
     * @param  NewItem  $item  Its facts.
     * @return Item|Refusal A refusal with code `malformed`: naming `numbered` for a donation that hands out
     *                      numbered units; naming `prices` for a price paid once on an item with numbered
     *                      units, one with no amount on an item that is no donation, or one given twice;
     *                      naming `includedUnits` for included units on an item with no numbered units, or
     *                      a plan given twice. `unknownReference` naming the plan's id for a plan that does
     *                      not exist; `unavailable` for included units while their migration is pending.
     */
    public function create(NewItem $item): Item|Refusal
    {
        if ($item->donation && $item->numbered) {
            return new Refusal(RefusalCode::Malformed, 'A donation hands out no numbered units.', 'An item with numbered units is no donation.', ['numbered' => 'A donation is not numbered.']);
        }
        $refusal = $this->pricesRefusal($item->donation, $item->numbered, $item->terms) ?? $this->includedRefusal($item->numbered, $item->includedUnits);
        if ($refusal !== null) {
            return $refusal;
        }
        $plans = $this->plansOf($item->includedUnits);
        if ($plans instanceof Refusal) {
            return $plans;
        }

        return $this->database->transaction(function () use ($item, $plans): Item {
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
            if ($item->includedUnits !== []) {
                $this->setIncludedUnits($record, $item->includedUnits, $plans);
            }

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
     *                      pictures; naming `includedUnits` for included units on an item with no numbered
     *                      units, or a plan given twice. `unknownReference` naming the plan's id for a plan that does not exist;
     *                      `unavailable` for included units while their migration is pending. Nothing is
     *                      changed where it refuses.
     */
    public function change(Item $item, ItemChange $change): Item|Refusal
    {
        $refusal = ($change->terms === null ? null : $this->pricesRefusal($item->donation, $item->numbered, $change->terms))
            ?? ($change->includedUnits === null ? null : $this->includedRefusal($item->numbered, $change->includedUnits));
        if ($refusal !== null) {
            return $refusal;
        }
        $plans = $this->plansOf($change->includedUnits ?? []);
        if ($plans instanceof Refusal) {
            return $plans;
        }

        return $this->database->transaction(function () use ($item, $change, $plans): Item|Refusal {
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
            if ($change->includedUnits !== null && $this->includedUnits->isThere()) {
                $this->setIncludedUnits($stored, $change->includedUnits, $plans);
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
     * Set an item's included units whole: an offered row whose plan is given keeps its row and id, and its
     * units where they change; one not given is removed where no holding's term names it, and is otherwise
     * kept as no longer offered; one that is new is made. A row that does not change is not written.
     *
     * @param  Item  $item  The item, saved, with numbered units.
     * @param  list<IncludedUnitInput>  $rows  The rows, each plan once.
     * @param  array<string, Plan>  $plans  The plans they name, by their public ids.
     */
    private function setIncludedUnits(Item $item, array $rows, array $plans): void
    {
        $given = [];
        foreach ($rows as $row) {
            $given[$plans[$row->recordId]->id] = $row->units;
        }
        foreach (ItemIncludedUnit::query()->where('item_id', $item->id)->where('offered', true)->lockForUpdate()->orderBy('id')->get()->all() as $existing) {
            if (! isset($given[$existing->plan_id])) {
                if (RecurringItemPeriod::query()->where('item_included_unit_id', $existing->id)->exists()) {
                    $existing->offered = false;
                    $existing->save();
                } else {
                    $existing->delete();
                }

                continue;
            }
            $existing->units = $given[$existing->plan_id];
            unset($given[$existing->plan_id]);
            if ($existing->isDirty()) {
                $existing->save();
            }
        }
        foreach ($rows as $row) {
            $planKey = $plans[$row->recordId]->id;
            if (isset($given[$planKey])) {
                (new ItemIncludedUnit(['item_id' => $item->id, 'plan_id' => $planKey, 'units' => $row->units, 'offered' => true]))->save();
            }
        }
    }

    /**
     * The refusal of included units an item may not have, if they are: any on an item with no numbered
     * units; a plan given twice; any while their migration is pending.
     *
     * @param  bool  $numbered  Whether the item hands out numbered units.
     * @param  list<IncludedUnitInput>  $rows  The rows.
     */
    private function includedRefusal(bool $numbered, array $rows): ?Refusal
    {
        if ($rows === []) {
            return null;
        }
        if (! $this->includedUnits->isThere()) {
            return new Refusal(RefusalCode::Unavailable, "You can't set the units an item includes until the update finishes.", 'The migration that adds item_included_units has not run.');
        }
        if (! $numbered) {
            return new Refusal(RefusalCode::Malformed, 'Only an item with numbered units includes units with a plan.', 'includedUnits is given only for an item with numbered units (SVC-11).', ['includedUnits' => 'Only for an item with numbered units.']);
        }
        $seen = [];
        foreach ($rows as $row) {
            $key = $row->type->value.':'.$row->recordId;
            if (isset($seen[$key])) {
                return new Refusal(RefusalCode::Malformed, 'Each plan is given once.', 'Two rows of includedUnits name the same plan.', ['includedUnits' => 'Each plan once.']);
            }
            $seen[$key] = true;
        }

        return null;
    }

    /**
     * The plans some rows of included units name, by their public ids; refused where one names none.
     *
     * @param  list<IncludedUnitInput>  $rows  The rows.
     * @return array<string, Plan>|Refusal A refusal with code `unknownReference` naming the row's plan id.
     */
    private function plansOf(array $rows): array|Refusal
    {
        if ($rows === []) {
            return [];
        }
        $plans = Plan::query()->whereIn('public_id', array_values(array_unique(array_map(static fn (IncludedUnitInput $row): string => $row->recordId, $rows))))->get()->keyBy('public_id')->all();
        foreach ($rows as $index => $row) {
            if (! isset($plans[$row->recordId])) {
                return new Refusal(RefusalCode::UnknownReference, 'That plan does not exist.', 'No plan has this id.', ["includedUnits.{$index}.planId" => 'No plan has this id.']);
            }
        }

        /** @var array<string, Plan> $plans */
        return $plans;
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
