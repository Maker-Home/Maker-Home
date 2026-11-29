<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Certifications\HeldCertifications;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\IncludedUnitType;
use App\Enums\Items\ItemPriceTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\ItemPrice;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Memberships\Plan;
use App\Models\Permissions\Role;
use App\Models\Pricing\TaxClass;
use App\Services\Permissions\RoleHoldings;
use App\Services\Pricing\TaxTable;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemChange;
use App\Support\Items\ItemPriceInput;
use App\Support\Items\NewItem;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionResolverInterface;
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
 * membership on it as a whole, or with a role or a certification, for each person who holds it (SVC-11,
 * MEM-3): data on the item, as a price is, set whole, one row at most for a plan, a role or a
 * certification among those offered. A role retired, or a certification deleted, is not given a row. A
 * row whose record is sent again keeps its id, and one new is made. A row
 * left out is removed where no holding's term names it, and is otherwise kept, as no longer offered, as a
 * price taken off is kept, so the term still names what it was given under: it gives no room from
 * then on, and sending its record again makes a new row. Lowering or taking out a row refuses nothing:
 * holdings given a term under it keep that term, and each is covered again, or not, on its next due day.
 */
final readonly class Items
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency, which every price is in.
     * @param  TaxTable  $taxTable  Sets an item apart in a tax class.
     * @param  ItemPictures  $pictures  Puts an item's pictures in order.
     * @param  IncludedUnitsTable  $includedUnits  Whether the included units are there yet.
     * @param  RoleHoldings  $roles  The roles in use, which a row may name.
     * @param  HeldCertifications  $certifications  The certifications not deleted, which a row may name.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private SettingsReader $settings,
        private TaxTable $taxTable,
        private ItemPictures $pictures,
        private IncludedUnitsTable $includedUnits,
        private RoleHoldings $roles,
        private HeldCertifications $certifications,
    ) {}

    /**
     * Make an item with its prices.
     *
     * @param  NewItem  $item  Its facts.
     * @return Item|Refusal A refusal with code `malformed`: naming `numbered` for a donation that hands out
     *                      numbered units; naming `prices` for a price paid once on an item with numbered
     *                      units, one with no amount on an item that is no donation, or one given twice;
     *                      naming `includedUnits` for included units on an item with no numbered units, or
     *                      a record given twice. `unknownReference` naming the row's id for a plan that
     *                      does not exist, or a role or a certification that does not exist or is retired;
     *                      `unavailable` for included units while their migration is pending.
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
        $records = $this->recordsOf($item->includedUnits);
        if ($records instanceof Refusal) {
            return $records;
        }

        return $this->connections->connection()->transaction(function () use ($item, $records): Item {
            $record = new Item([
                'name' => $item->name,
                'description' => $item->description,
                'donation' => $item->donation,
                'numbered' => $item->numbered,
                'taken_by' => $item->takenBy,
                'grace_period_seconds' => $item->gracePeriodSeconds,
                'offered' => $item->offered,
                'shown_in_store' => $item->shownInStore,
            ]);
            $record->save();
            $this->setTerms($record, $item->terms);
            if ($item->includedUnits !== []) {
                $this->setIncludedUnits($record, $item->includedUnits, $records);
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
     *                      units, or a record given twice. `unknownReference` naming the row's id for a
     *                      plan that does not exist, or a role or a certification that does not exist or
     *                      is retired; `unavailable` for included units while their migration is pending. Nothing is
     *                      changed where it refuses.
     */
    public function change(Item $item, ItemChange $change): Item|Refusal
    {
        $refusal = ($change->terms === null ? null : $this->pricesRefusal($item->donation, $item->numbered, $change->terms))
            ?? ($change->includedUnits === null ? null : $this->includedRefusal($item->numbered, $change->includedUnits));
        if ($refusal !== null) {
            return $refusal;
        }
        $records = $this->recordsOf($change->includedUnits ?? [], $item);
        if ($records instanceof Refusal) {
            return $records;
        }

        return $this->connections->connection()->transaction(function () use ($item, $change, $records): Item|Refusal {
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
                'shown_in_store' => $change->shownInStore,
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
                $this->setIncludedUnits($stored, $change->includedUnits, $records);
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
     * The items that have some names, the first made of each name, by name.
     *
     * @param  list<string>  $names  The names.
     * @return array<string, Item>
     */
    public function named(array $names): array
    {
        $named = [];
        foreach (Item::query()->whereIn('name', $names)->orderBy('id')->get()->all() as $item) {
            $named[$item->name] ??= $item;
        }

        return $named;
    }

    /**
     * One page of the items, the oldest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  bool  $offeredOnly  Whether only the items offered now that the Store shows are listed, or
     *                             every item (SVC-13).
     * @param  ?bool  $donation  Only donations where true, only items that are no donation where false;
     *                           null for both.
     * @return Page<Item>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, bool $offeredOnly, ?bool $donation = null): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($offeredOnly, $donation);

        /** @var Page<Item>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * An item's place in the list of items as {@see self::page()} gives it, from the same query: the items on
     * either side, its place and the total. One the list does not keep keeps its place by its row key and is
     * not in the list.
     *
     * @param  Item  $item  The item.
     * @param  bool  $offeredOnly  Whether only the items offered now that the Store shows are listed, or
     *                             every item (SVC-13).
     * @param  ?bool  $donation  Only donations where true, only items that are no donation where false;
     *                           null for both.
     * @return Neighbors<Item>
     */
    public function neighbors(Item $item, bool $offeredOnly, ?bool $donation): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($offeredOnly, $donation);

        /** @var Neighbors<Item> */
        return $this->pager->neighbors($query, $item);
    }

    /**
     * One page of the items a course or an event lists, in the order it lists them, those the Store does
     * not show among them (EVT-45, SVC-13): a list of twenty at most, held whole and cut to the page.
     *
     * @param  list<Item>  $listed  The items listed, in order.
     * @param  PageRequest  $page  The page asked for.
     * @param  bool  $offeredOnly  Whether only the items offered now are listed, or those not offered too.
     * @param  ?bool  $donation  Only donations where true, only items that are no donation where false;
     *                           null for both.
     * @param  string  $boundTo  What the list is kept to, which its cursor is bound to.
     * @return Page<Item>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function listedPage(array $listed, PageRequest $page, bool $offeredOnly, ?bool $donation, string $boundTo): Page|Refusal
    {
        return $this->pager->slice(self::listedKept($listed, $offeredOnly, $donation), $page, static fn (Item $item): string => $item->public_id, false, 'listItems:'.$boundTo);
    }

    /**
     * An item's place in the items a course or an event lists, as {@see self::listedPage()} gives them, from the
     * same items kept: the items on either side, its place and the total. One the list does not keep has no
     * place there, and nothing on either side.
     *
     * @param  list<Item>  $listed  The items listed, in order.
     * @param  Item  $item  The item.
     * @param  bool  $offeredOnly  Whether only the items offered now are listed, or those not offered too.
     * @param  ?bool  $donation  Only donations where true, only items that are no donation where false;
     *                           null for both.
     * @return Neighbors<Item>
     */
    public function listedNeighbors(array $listed, Item $item, bool $offeredOnly, ?bool $donation): Neighbors
    {
        $kept = self::listedKept($listed, $offeredOnly, $donation);
        $at = array_search($item->id, array_map(static fn (Item $one): int => $one->id, $kept), true);
        if (! is_int($at)) {
            /** @var Neighbors<Item> */
            return new Neighbors(null, null, null, count($kept), false, false);
        }

        /** @var Neighbors<Item> */
        return new Neighbors($kept[$at - 1] ?? null, $kept[$at + 1] ?? null, $at + 1, count($kept), false, true);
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
     * The items a course or an event lists that its list keeps, in its order, as a page of them and an item's
     * place among them both read them.
     *
     * @param  list<Item>  $listed  The items listed, in order.
     * @param  bool  $offeredOnly  Whether only the items offered now are kept.
     * @param  ?bool  $donation  Only donations where true, only items that are no donation where false;
     *                           null for both.
     * @return list<Item>
     */
    private static function listedKept(array $listed, bool $offeredOnly, ?bool $donation): array
    {
        return array_values(array_filter($listed, static fn (Item $item): bool => (! $offeredOnly || $item->offered) && ($donation === null || $item->donation === $donation)));
    }

    /**
     * The list of items, as a page of it and an item's place in it both read it, the oldest first.
     *
     * @param  bool  $offeredOnly  Whether only the items offered now that the Store shows are listed.
     * @param  ?bool  $donation  Only donations where true, only items that are no donation where false;
     *                           null for both.
     * @return Builder<Item>
     */
    private function listQuery(bool $offeredOnly, ?bool $donation): Builder
    {
        return Item::query()
            ->when($offeredOnly, static fn (Builder $offered): Builder => $offered->where('offered', true)->where('shown_in_store', true))
            ->when($donation !== null, static fn (Builder $kept): Builder => $kept->where('donation', $donation))
            ->orderBy('id');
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
     * Set an item's included units whole: an offered row whose record is given keeps its row and id, and
     * its units where they change; one not given is removed where no holding's term names it, and is
     * otherwise kept as no longer offered; one that is new is made. A row that does not change is not
     * written.
     *
     * @param  Item  $item  The item, saved, with numbered units.
     * @param  list<IncludedUnitInput>  $rows  The rows, each record once.
     * @param  array<string, int>  $records  The row keys of the records they name, by type and public id ({@see recordsOf()}).
     */
    private function setIncludedUnits(Item $item, array $rows, array $records): void
    {
        $given = [];
        foreach ($rows as $row) {
            $given[$row->type->value.':'.$records[self::recordOf($row)]] = $row->units;
        }
        foreach (ItemIncludedUnit::query()->where('item_id', $item->id)->where('offered', true)->lockForUpdate()->orderBy('id')->get()->all() as $existing) {
            $key = $existing->type()->value.':'.$existing->recordKey();
            if (! isset($given[$key])) {
                if (RecurringItemPeriod::query()->where('item_included_unit_id', $existing->id)->exists()) {
                    $existing->offered = false;
                    $existing->save();
                } else {
                    $existing->delete();
                }

                continue;
            }
            $existing->units = $given[$key];
            unset($given[$key]);
            if ($existing->isDirty()) {
                $existing->save();
            }
        }
        foreach ($rows as $row) {
            $recordKey = $records[self::recordOf($row)];
            if (isset($given[$row->type->value.':'.$recordKey])) {
                $column = match ($row->type) {
                    IncludedUnitType::Plan => 'plan_id',
                    IncludedUnitType::Role => 'role_id',
                    IncludedUnitType::Certification => 'certification_id',
                };
                (new ItemIncludedUnit(['item_id' => $item->id, $column => $recordKey, 'units' => $row->units, 'offered' => true]))->save();
            }
        }
    }

    /**
     * The refusal of included units an item may not have, if they are: any on an item with no numbered
     * units; a record given twice; any while their migration is pending, and a role's or a
     * certification's while the migration that adds them is.
     *
     * @param  bool  $numbered  Whether the item hands out numbered units.
     * @param  list<IncludedUnitInput>  $rows  The rows.
     */
    private function includedRefusal(bool $numbered, array $rows): ?Refusal
    {
        if ($rows === []) {
            return null;
        }
        $pending = new Refusal(RefusalCode::Unavailable, "You can't set the units an item includes until the update finishes.", 'The migration that adds item_included_units, or its role and certification columns, has not run.');
        if (! $this->includedUnits->isThere()) {
            return $pending;
        }
        if (array_filter($rows, static fn (IncludedUnitInput $row): bool => $row->type !== IncludedUnitType::Plan) !== [] && ! $this->includedUnits->takesRolesAndCertifications()) {
            return $pending;
        }
        if (! $numbered) {
            return new Refusal(RefusalCode::Malformed, 'Only an item with numbered units includes units.', 'includedUnits is given only for an item with numbered units (SVC-11).', ['includedUnits' => 'Only for an item with numbered units.']);
        }
        $seen = [];
        foreach ($rows as $row) {
            $key = self::recordOf($row);
            if (isset($seen[$key])) {
                return new Refusal(RefusalCode::Malformed, 'Each plan, role or certification is given once.', 'Two rows of includedUnits name the same record.', ['includedUnits' => 'Each record once.']);
            }
            $seen[$key] = true;
        }

        return null;
    }

    /**
     * The row keys of the records some rows of included units name, by type and public id; refused where
     * one names no plan, or no role in use, or no certification not deleted. A row the item has offered
     * already, sent with the same units, is accepted whatever has become of its role or certification since,
     * so the item's other rows can still be saved; it gives no room while its role is retired.
     *
     * @param  list<IncludedUnitInput>  $rows  The rows.
     * @param  ?Item  $item  The item being changed; null for one being made.
     * @return array<string, int>|Refusal A refusal with code `unknownReference` naming the row's id.
     */
    private function recordsOf(array $rows, ?Item $item = null): array|Refusal
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[$row->type->value][] = $row->recordId;
        }
        $found = [];
        if (isset($ids[IncludedUnitType::Plan->value])) {
            foreach (Plan::query()->whereIn('public_id', array_values(array_unique($ids[IncludedUnitType::Plan->value])))->get() as $plan) {
                $found[IncludedUnitType::Plan->value.':'.$plan->public_id] = $plan->id;
            }
        }
        if (isset($ids[IncludedUnitType::Role->value])) {
            foreach ($this->roles->inUse()->whereIn('public_id', array_values(array_unique($ids[IncludedUnitType::Role->value])))->get() as $role) {
                $found[IncludedUnitType::Role->value.':'.$role->public_id] = $role->id;
            }
        }
        if (isset($ids[IncludedUnitType::Certification->value])) {
            foreach ($this->certifications->inUse(array_values(array_unique($ids[IncludedUnitType::Certification->value]))) as $certification) {
                $found[IncludedUnitType::Certification->value.':'.$certification->public_id] = $certification->id;
            }
        }
        $kept = $item === null ? [] : $this->keptRows($item);
        foreach ($rows as $index => $row) {
            $keptRow = $kept[self::recordOf($row)] ?? null;
            if (! isset($found[self::recordOf($row)]) && $keptRow !== null && $keptRow->units === $row->units) {
                $found[self::recordOf($row)] = $keptRow->recordKey();
            }
            if (! isset($found[self::recordOf($row)])) {
                [$words, $field] = match ($row->type) {
                    IncludedUnitType::Plan => ['That plan does not exist.', 'planId'],
                    IncludedUnitType::Role => ['That role does not exist.', 'roleId'],
                    IncludedUnitType::Certification => ['That certification does not exist.', 'certificationId'],
                };

                return new Refusal(RefusalCode::UnknownReference, $words, "No {$row->type->value} has this id, or it is retired.", ["includedUnits.{$index}.{$field}" => "No {$row->type->value} has this id."]);
            }
        }

        return $found;
    }

    /**
     * The offered rows of an item that name a role or a certification, by type and the record's public id,
     * whatever has become of the record.
     *
     * @param  Item  $item  The item.
     * @return array<string, ItemIncludedUnit>
     */
    private function keptRows(Item $item): array
    {
        if (! $this->includedUnits->takesRolesAndCertifications()) {
            return [];
        }
        $rows = ItemIncludedUnit::query()->where('item_id', $item->id)->where('offered', true)->where(static fn (Builder $either): Builder => $either->whereNotNull('role_id')->orWhereNotNull('certification_id'))->get()->all();
        $roles = Role::query()->whereIn('id', array_values(array_filter(array_map(static fn (ItemIncludedUnit $row): ?int => $row->role_id, $rows))))->pluck('public_id', 'id')->all();
        $certifications = $this->certifications->byKeys(array_values(array_filter(array_map(static fn (ItemIncludedUnit $row): ?int => $row->certification_id, $rows))));
        $kept = [];
        foreach ($rows as $row) {
            $publicId = $row->role_id !== null ? ($roles[$row->role_id] ?? null) : ($certifications[$row->recordKey()] ?? null)?->public_id;
            if (is_string($publicId)) {
                $kept[$row->type()->value.':'.$publicId] = $row;
            }
        }

        return $kept;
    }

    /**
     * A row's record as {@see recordsOf()} keys it: its type and the public id it names.
     *
     * @param  IncludedUnitInput  $row  The row.
     */
    private static function recordOf(IncludedUnitInput $row): string
    {
        return $row->type->value.':'.$row->recordId;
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
