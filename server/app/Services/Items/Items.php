<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\PlanTerm;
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
 * Extra items (docs/design.md SVC-1, SVC-3, PAY-67): the one place an item and the terms it is
 * offered on are made, changed, found and listed. Who may make or change one is the permission function's;
 * each change is audited.
 *
 * An item is offered on one or more terms, each a length with the price of one term of it, in the
 * organization's currency and never below nothing (the plan's decision 3). Setting the terms sets them
 * whole: each length given is offered at its price, and each length not given is taken off and kept as
 * not offered, since a holding may name it. The tax class an item's lines are set apart in is set apart
 * from its other facts, through the tax table, under the tax table's own permission and on advice where
 * the class is taxed (PAY-72). A change takes the item's row for update, so two changes of one item
 * take turns.
 */
final readonly class Items
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  TaxTable  $taxTable  Sets an item apart in a tax class.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private SettingsReader $settings,
        private TaxTable $taxTable,
    ) {}

    /**
     * Make an item with its terms.
     *
     * @param  NewItem  $item  Its facts.
     * @return Item|Refusal A refusal with code `currencyRefused` naming `terms` for a price in another
     *                      currency than the organization's.
     */
    public function create(NewItem $item): Item|Refusal
    {
        $refusal = $this->termsRefusal($item->terms);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($item): Item {
            $record = new Item([
                'name' => $item->name,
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
     * @return Item|Refusal A refusal with code `currencyRefused` naming `terms` for a price in another
     *                      currency than the organization's.
     */
    public function change(Item $item, ItemChange $change): Item|Refusal
    {
        $refusal = $change->terms === null ? null : $this->termsRefusal($change->terms);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($item, $change): Item {
            $stored = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $stored->fill(array_filter([
                'name' => $change->name,
                'taken_by' => $change->takenBy,
                'grace_period_seconds' => $change->gracePeriodSeconds,
                'offered' => $change->offered,
            ], static fn (mixed $value): bool => $value !== null));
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
     * @return Item|Refusal A refusal: `unknownReference` naming `taxClassKey` for a key no class has;
     *                      `malformed` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function setTaxClass(Item $item, ?string $classKey, ?string $advisedBy): Item|Refusal
    {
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
     * @return Page<Item>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, bool $offeredOnly): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Item::query()->when($offeredOnly, static fn (Builder $offered): Builder => $offered->where('offered', true))->orderBy('id');

        /** @var Page<Item>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The terms of each item, monthly before yearly, those taken off included.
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
        usort($rows, static fn (ItemPrice $a, ItemPrice $b): int => [$a->item_id, self::termOrder($a->term)] <=> [$b->item_id, self::termOrder($b->term)]);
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
     * Set an item's terms whole: each length given offered at its price, each other length taken off.
     * A term that does not change is not written.
     *
     * @param  Item  $item  The item, saved.
     * @param  list<ItemPriceInput>  $terms  The terms it is offered on from now.
     */
    private function setTerms(Item $item, array $terms): void
    {
        $given = [];
        foreach ($terms as $term) {
            $given[$term->term->value] = $term;
        }
        /** @var array<string, ItemPrice> $stored */
        $stored = [];
        foreach (ItemPrice::query()->where('item_id', $item->id)->lockForUpdate()->get()->all() as $row) {
            $stored[$row->term->value] = $row;
        }
        foreach (PlanTerm::cases() as $length) {
            $price = $given[$length->value] ?? null;
            $row = $stored[$length->value] ?? null;
            if ($price === null) {
                if ($row !== null && $row->offered) {
                    $row->offered = false;
                    $row->save();
                }

                continue;
            }
            $row ??= new ItemPrice(['item_id' => $item->id, 'term' => $length]);
            $row->fill(['price_amount' => $price->price->amount, 'price_currency' => $price->price->currency, 'offered' => true]);
            if ($row->isDirty()) {
                $row->save();
            }
        }
    }

    /**
     * The refusal of a price in another currency than the organization's, if one is.
     *
     * @param  list<ItemPriceInput>  $terms  The terms.
     */
    private function termsRefusal(array $terms): ?Refusal
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        foreach ($terms as $term) {
            if ($term->price->currency !== $currency) {
                return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in.', "A price is in {$term->price->currency}, and the organization charges in {$currency}.", ['terms' => "Each price in {$currency}."]);
            }
        }

        return null;
    }

    /**
     * Where a length stands among the terms: monthly first.
     *
     * @param  PlanTerm  $term  The length.
     */
    private static function termOrder(PlanTerm $term): int
    {
        return (int) array_search($term, PlanTerm::cases(), true);
    }
}
