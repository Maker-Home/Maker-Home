<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Items\UnitRelease;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\People\PersonListing;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\RecurringItemDetails;
use App\Support\Items\RecurringItemFilter;
use App\Support\Items\RecurringItemView;
use App\Support\People\PersonFilter;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the holdings of extra items (docs/design.md SVC-4, SVC-7, SVC-8, SVC-12): one by its id, a
 * page of them, and each read whole with the facts it stands on, a page read together, one query for each
 * type of fact. It writes nothing.
 *
 * Which units are held is answered here too: a unit is held by a holding whose take was not undone and
 * whose unit was not found empty, whatever the state of its payment (SVC-8).
 */
final readonly class RecurringItemReader
{
    /**
     * @param  CursorPager  $pager  Pages the lists.
     * @param  MembershipDays  $days  Today, for a list by state.
     * @param  IncludedUnitsTable  $includedUnits  Whether spans name included units yet.
     * @param  LedgerReader  $ledger  What the lines of the holdings still owe.
     * @param  PersonListing  $people  The people a search of holders finds, as the list of people finds them.
     */
    public function __construct(
        private CursorPager $pager,
        private MembershipDays $days,
        private IncludedUnitsTable $includedUnits,
        private LedgerReader $ledger,
        private PersonListing $people,
    ) {}

    /**
     * A holding by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?RecurringItem
    {
        return RecurringItem::query()->where('public_id', $publicId)->first();
    }

    /**
     * Some holdings by their public ids, read in one statement; an id of none is left out.
     *
     * @param  list<string>  $publicIds  The public ids.
     * @return array<string, RecurringItem> By public id.
     */
    public function findMany(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $found = [];
        foreach (RecurringItem::query()->whereIn('public_id', $publicIds)->orderBy('id')->get() as $holding) {
            $found[$holding->public_id] = $holding;
        }

        return $found;
    }

    /**
     * Some holdings by their row keys, read in one statement, in the order of their keys; a key of none is
     * left out.
     *
     * @param  list<int>  $keys  The row keys.
     * @return list<RecurringItem>
     */
    public function holdingsOfKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        /** @var list<RecurringItem> */
        return array_values(RecurringItem::query()->whereIn('id', $keys)->orderBy('id')->get()->all());
    }

    /**
     * Each holding read whole, in the order given.
     *
     * @param  list<RecurringItem>  $holdings  The holdings.
     * @return list<RecurringItemView>
     */
    public function views(array $holdings): array
    {
        if ($holdings === []) {
            return [];
        }
        $keys = array_map(static fn (RecurringItem $holding): int => $holding->id, $holdings);
        /** @var array<int, Item> $items */
        $items = Item::query()->whereIn('id', array_unique(array_map(static fn (RecurringItem $holding): int => $holding->item_id, $holdings)))->get()->keyBy('id')->all();
        /** @var array<int, ItemPrice> $terms */
        $terms = ItemPrice::query()->whereIn('id', array_unique(array_map(static fn (RecurringItem $holding): int => $holding->item_price_id, $holdings)))->get()->keyBy('id')->all();
        $unitKeys = array_values(array_filter(array_map(static fn (RecurringItem $holding): ?int => $holding->item_unit_id, $holdings), static fn (?int $key): bool => $key !== null));
        /** @var array<int, ItemUnit> $units */
        $units = $unitKeys === [] ? [] : ItemUnit::query()->whereIn('id', $unitKeys)->get()->keyBy('id')->all();
        $personKeys = array_unique([...array_map(static fn (RecurringItem $holding): int => $holding->holder_person_id, $holdings), ...array_map(static fn (RecurringItem $holding): int => $holding->payer_person_id, $holdings)]);
        /** @var array<int, Person> $people */
        $people = Person::query()->whereIn('id', $personKeys)->get()->keyBy('id')->all();
        $paidThrough = $this->paidThroughOf($keys);
        $included = $this->latestIncludedOf($keys);
        /** @var array<int, UnitRelease> $releases */
        $releases = UnitRelease::query()->whereIn('recurring_item_id', $keys)->get()->keyBy('recurring_item_id')->all();

        $days = $this->days;

        return array_map(static function (RecurringItem $holding) use ($items, $terms, $units, $people, $paidThrough, $included, $releases, $days): RecurringItemView {
            $item = $items[$holding->item_id];
            $release = $releases[$holding->id] ?? null;

            return new RecurringItemView(
                $holding,
                $item,
                $terms[$holding->item_price_id],
                $holding->item_unit_id === null ? null : $units[$holding->item_unit_id],
                $people[$holding->holder_person_id],
                $people[$holding->payer_person_id],
                new RecurringItemDetails($holding->isUndone(), $holding->ending_asked_at !== null, $release !== null, $paidThrough[$holding->id] ?? null, $item->graceDays(), $item->donation, $included[$holding->id] ?? null, $item->clear_days, $holding->ending_asked_at === null ? null : $days->dayOf($holding->ending_asked_at)),
                $release,
            );
        }, $holdings);
    }

    /**
     * One holding read whole.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public function view(RecurringItem $holding): RecurringItemView
    {
        return $this->views([$holding])[0];
    }

    /**
     * Which of some holdings have a line still open, a line of their own type that still owes something,
     * read together: a term raised and not yet paid in full, its charge under way or followed by a case.
     *
     * @param  list<RecurringItemView>  $views  The holdings.
     * @return array<int, true> By the holdings' row keys; a holding with no line open is left out.
     */
    public function withOpenLines(array $views): array
    {
        if ($views === []) {
            return [];
        }
        $keys = [];
        foreach ($views as $view) {
            $keys[$view->lineType()->value.':'.$view->holding->public_id] = $view->holding->id;
        }
        $types = array_values(array_unique(array_map(static fn (RecurringItemView $view): string => $view->lineType()->value, $views)));
        $lines = array_values(InvoiceLine::query()->whereIn('type', $types)->whereIn('for_record', array_map(static fn (RecurringItemView $view): string => $view->holding->public_id, $views))->where('amount', '>', 0)->orderBy('id')->get()->all());
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $open = [];
        foreach ($lines as $line) {
            $holdingKey = $keys[$line->type->value.':'.$line->for_record] ?? null;
            if ($holdingKey !== null && isset($figures[$line->id]) && $figures[$line->id]->owed() > 0) {
                $open[$holdingKey] = true;
            }
        }

        return $open;
    }

    /**
     * The last paid day of each holding.
     *
     * @param  list<int>  $holdingKeys  The holdings' row keys.
     * @return array<int, string> `Y-m-d`, by the holdings' row keys; a holding with nothing paid is left out.
     */
    public function paidThroughOf(array $holdingKeys): array
    {
        if ($holdingKeys === []) {
            return [];
        }
        $paid = [];
        foreach (RecurringItemPeriod::query()->whereIn('recurring_item_id', $holdingKeys)->groupBy('recurring_item_id')->selectRaw('recurring_item_id, max(ends_on) as paid_through')->toBase()->get() as $row) {
            $paid[(int) $row->recurring_item_id] = (string) $row->paid_through;
        }

        return $paid;
    }

    /**
     * The row of included units each holding's latest span was given under, the span with the latest last
     * day, the latest made among equals (SVC-11). Nothing is asked while the migration that adds the
     * included units is pending.
     *
     * @param  list<int>  $holdingKeys  The holdings' row keys.
     * @return array<int, int> The rows' keys, by the holdings' row keys; a holding whose latest span names
     *                         no row is left out.
     */
    private function latestIncludedOf(array $holdingKeys): array
    {
        if ($holdingKeys === [] || ! $this->includedUnits->isThere()) {
            return [];
        }
        $included = [];
        $latest = RecurringItemPeriod::query()->whereIn('recurring_item_id', $holdingKeys)
            ->selectRaw('distinct on (recurring_item_id) recurring_item_id, item_included_unit_id')
            ->orderBy('recurring_item_id')->orderByDesc('ends_on')->orderByDesc('id')->toBase()->get();
        foreach ($latest as $row) {
            if ($row->item_included_unit_id !== null) {
                $included[(int) $row->recurring_item_id] = (int) $row->item_included_unit_id;
            }
        }

        return $included;
    }

    /**
     * Which of some units are held: taken by a holding whose take was not undone and whose unit was not
     * found empty.
     *
     * @param  list<int>  $unitKeys  The units' row keys.
     * @return list<int> The row keys of those held.
     */
    public function heldUnitKeys(array $unitKeys): array
    {
        if ($unitKeys === []) {
            return [];
        }

        return array_values(array_unique(array_map('intval', $this->holding()->whereIn('item_unit_id', $unitKeys)->pluck('item_unit_id')->all())));
    }

    /**
     * The holdings that hold some units now, read in one statement.
     *
     * @param  list<int>  $unitKeys  The units' row keys.
     * @return array<int, RecurringItem> By the units' row keys; a unit no holding holds is left out.
     */
    public function holdingsOfUnits(array $unitKeys): array
    {
        if ($unitKeys === []) {
            return [];
        }
        $holdings = [];
        foreach ($this->holding()->whereIn('item_unit_id', $unitKeys)->orderBy('id')->get() as $holding) {
            $holdings[(int) $holding->item_unit_id] = $holding;
        }

        return $holdings;
    }

    /**
     * The holding that holds a unit now; null where none does.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public function holdingOfUnit(ItemUnit $unit): ?RecurringItem
    {
        return $this->holding()->where('item_unit_id', $unit->id)->orderByDesc('id')->first();
    }

    /**
     * Whether a charge ordered by a take of an item for a person is not settled yet, in any state the
     * charge's own rule does not call settled (PAY-16). It is a charge of a holding of the item that the person
     * holds, or, for a price paid once, which makes no holding and records no holder, a charge of the item
     * to the person who pays for them. Read under the item's lock that every take takes first, so of two
     * takes the second sees the first one's charge.
     *
     * @param  Item  $item  The item.
     * @param  Person  $holder  Who the take is for.
     * @param  Person  $payer  Who pays for them.
     */
    public function takeChargeUnderWay(Item $item, Person $holder, Person $payer): bool
    {
        $holdings = RecurringItem::query()->where('item_id', $item->id)->where('holder_person_id', $holder->id)->select('public_id');
        $notSettled = array_map(static fn (PaymentsChargeState $state): string => $state->value, array_values(array_filter(PaymentsChargeState::cases(), static fn (PaymentsChargeState $state): bool => ! $state->isSettled())));
        $chargedFor = static fn (): Builder => ChargeLine::query()->join('invoice_lines', 'invoice_lines.id', '=', 'charge_lines.invoice_line_id')->select('charge_lines.charge_id');

        return Charge::query()
            ->where('origin', PaymentsChargeOrigin::ItemTaken->value)
            ->whereIn('state', $notSettled)
            ->where(static fn (Builder $either): Builder => $either
                ->whereIn('id', $chargedFor()->whereIn('invoice_lines.for_record', $holdings))
                ->orWhere(static fn (Builder $once): Builder => $once->where('person_id', $payer->id)->whereIn('id', $chargedFor()->where('invoice_lines.for_record', $item->public_id))))
            ->exists();
    }

    /**
     * One page of the holdings a filter keeps, the oldest first. Where a holding stands is derived, so the
     * holdings are kept to the filter as their facts are read, and the page is cut from those kept.
     *
     * @param  RecurringItemFilter  $filter  What to keep to.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecurringItem>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RecurringItemFilter $filter, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->listQuery($filter);

        /** @var Page<RecurringItem>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The holdings a filter keeps, the oldest first, unpaged: the query the list pages ({@see self::page()}).
     * Where a holding stands is derived, so a filter on it reads the holdings' facts here, today, and
     * keeps the query to those it keeps. Words are found in the holder's name by the list of people's own
     * search ({@see PersonListing::query()}), so the two never part.
     *
     * @param  RecurringItemFilter  $filter  What to keep to.
     * @return Builder<RecurringItem>
     */
    public function listQuery(RecurringItemFilter $filter): Builder
    {
        $query = RecurringItem::query()->orderBy('id');
        if ($filter->itemKey !== null) {
            $query->where('item_id', $filter->itemKey);
        }
        if ($filter->holderKey !== null) {
            $query->where('holder_person_id', $filter->holderKey);
        }
        if ($filter->billedBy !== null) {
            $query->where('billed_by', $filter->billedBy->value);
        }
        if ($filter->words !== []) {
            $holders = $this->people->query(new PersonFilter(words: $filter->words, searchesProfile: $filter->searchesProfile))->reorder()->select('id');
            $query->whereIn('holder_person_id', $holders);
        }
        if ($filter->holderOrPayerKey !== null) {
            $key = $filter->holderOrPayerKey;
            $query->where(static fn (Builder $either): Builder => $either->where('holder_person_id', $key)->orWhere('payer_person_id', $key));
        }
        if ($filter->state !== null || $filter->expiringBefore !== null || $filter->included !== null) {
            $today = $this->days->today();
            $kept = [];
            foreach ((clone $query)->get()->chunk(200) as $chunk) {
                /** @var list<RecurringItem> $holdings */
                $holdings = array_values($chunk->all());
                foreach ($this->views($holdings) as $view) {
                    if ($filter->keeps($view, $today)) {
                        $kept[] = $view->holding->id;
                    }
                }
            }
            $query->whereIn('id', $kept);
        }

        return $query;
    }

    /**
     * The holdings that hold their unit: not undone and not found empty.
     *
     * @return Builder<RecurringItem>
     */
    private function holding(): Builder
    {
        return RecurringItem::query()
            ->whereNotNull('item_unit_id')
            ->whereNull('undone_at')
            ->whereNotIn('id', UnitRelease::query()->select('recurring_item_id'));
    }
}
