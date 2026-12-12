<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Items\UnitRelease;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Items\RecurringItemDetails;
use App\Support\Items\RecurringItemView;
use App\Support\Memberships\MembershipDetails;

/**
 * The holdings of extra items as they were on file at a moment, for the storage reports (docs/design.md
 * SVC-7, REP-2, P6): each holding recorded by then, read whole with the facts recorded by then, so that a
 * run for a past day gives what was true at that day's end. A take undone, an ending asked for, a paid span
 * and the confirming that a unit was found empty each count from the moment they were recorded.
 *
 * Two things are read as they are now, since their earlier values are not kept with the day they changed:
 * an item's grace, and the names and numbers an item and a unit carry. It writes nothing.
 */
final readonly class RecurringItemsAt
{
    /** How many holdings are read together. */
    private const int CHUNK = 500;

    /**
     * @param  MembershipDays  $days  The day a moment falls on.
     */
    public function __construct(private MembershipDays $days) {}

    /**
     * The holdings on file at a moment, the oldest first, read whole in chunks.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  bool  $withUnitOnly  Whether to keep to the holdings that hand out a numbered unit.
     * @return \Generator<int, list<RecurringItemView>>
     */
    public function chunks(\DateTimeImmutable $at, bool $withUnitOnly): \Generator
    {
        $query = RecurringItem::query()->where('created_at', '<=', self::text($at))->orderBy('id');
        if ($withUnitOnly) {
            $query->whereNotNull('item_unit_id');
        }
        foreach ($query->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            /** @var list<RecurringItem> $holdings */
            $holdings = array_values($chunk->all());
            yield $this->views($holdings, $at);
        }
    }

    /**
     * The first day a holding that occupies its unit unpaid stood expired or ended, `Y-m-d`: for one
     * expired, the day after its grace ran out; for one whose ending was asked for, the later of the day
     * after its last paid day and the day ending it was asked for.
     *
     * @param  RecurringItemView  $view  The holding, read at the moment.
     */
    public function overSince(RecurringItemView $view): string
    {
        $paidThrough = $view->details->paidThrough;
        $asked = $view->holding->ending_asked_at;
        if (! $view->details->endingAsked || $asked === null) {
            return MembershipDetails::addDays((string) $paidThrough, $view->details->graceDays + 1);
        }
        $askedOn = $this->days->dayOf($asked);
        if ($paidThrough === null) {
            return $askedOn;
        }

        return max(MembershipDetails::addDays($paidThrough, 1), $askedOn);
    }

    /**
     * Each holding read whole with what was recorded of it by a moment, in the order given.
     *
     * @param  list<RecurringItem>  $holdings  The holdings.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RecurringItemView>
     */
    private function views(array $holdings, \DateTimeImmutable $at): array
    {
        if ($holdings === []) {
            return [];
        }
        $moment = self::text($at);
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
        $paidThrough = [];
        foreach (RecurringItemPeriod::query()->whereIn('recurring_item_id', $keys)->where('created_at', '<=', $moment)->groupBy('recurring_item_id')->selectRaw('recurring_item_id, max(ends_on) as paid_through')->toBase()->get() as $row) {
            $paidThrough[(int) $row->recurring_item_id] = (string) $row->paid_through;
        }
        /** @var array<int, UnitRelease> $releases */
        $releases = UnitRelease::query()->whereIn('recurring_item_id', $keys)->where('confirmed_at', '<=', $moment)->get()->keyBy('recurring_item_id')->all();

        return array_map(static function (RecurringItem $holding) use ($at, $items, $terms, $units, $people, $paidThrough, $releases): RecurringItemView {
            $item = $items[$holding->item_id];
            $release = $releases[$holding->id] ?? null;
            $undone = $holding->undone_at !== null && $holding->undone_at <= $at;
            $endingAsked = $holding->ending_asked_at !== null && $holding->ending_asked_at <= $at;

            return new RecurringItemView(
                $holding,
                $item,
                $terms[$holding->item_price_id],
                $holding->item_unit_id === null ? null : $units[$holding->item_unit_id],
                $people[$holding->holder_person_id],
                $people[$holding->payer_person_id],
                new RecurringItemDetails($undone, $endingAsked, $release !== null, $paidThrough[$holding->id] ?? null, $item->graceDays()),
                $release,
            );
        }, $holdings);
    }

    /**
     * A moment as the database compares it, with its microseconds and its offset.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function text(\DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
