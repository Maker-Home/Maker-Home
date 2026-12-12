<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Items\UnitOccupancy;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Items\ItemWaitlistEntryEnd;
use App\Enums\Items\ItemWaitlistEntryState;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The waitlists of extra items as they stand (docs/design.md SVC-10): where each entry stands and its
 * position in line, worked out when asked and never stored; the units the waitlist asks of an item, which
 * are free to nobody else; how many units are free to a person; and the pages of a list. It writes nothing.
 *
 * A unit is free to the waitlist while it is neither retired nor held. The waitlist asks one unit for each
 * entry not ended whose person may take the item now, which is a person in good standing at an item
 * that is offered. Anyone else may take only the units beyond those; a person whose entry holds a live offer
 * is held back by the other live offers alone.
 */
final readonly class ItemWaitlistReader
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  UnitOccupancy  $occupancy  Which units are held.
     * @param  MembershipStatuses  $statuses  Whose person may take an item now.
     * @param  MembershipDays  $days  The time now.
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(
        private UnitOccupancy $occupancy,
        private MembershipStatuses $statuses,
        private MembershipDays $days,
        private CursorPager $pager,
    ) {}

    /**
     * An entry by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?ItemWaitlistEntry
    {
        return ItemWaitlistEntry::query()->where('public_id', $publicId)->first();
    }

    /**
     * Where an entry stands, by the first that fits: accepted or left, as it ended; closed, where its
     * item is no longer offered; offered, while its offer's time is ahead; waiting.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     * @param  bool  $itemOffered  Whether its item is offered now.
     */
    public function stateOf(ItemWaitlistEntry $entry, bool $itemOffered): ItemWaitlistEntryState
    {
        return match (true) {
            $entry->ended_as === ItemWaitlistEntryEnd::Accepted => ItemWaitlistEntryState::Accepted,
            $entry->ended_as === ItemWaitlistEntryEnd::Left => ItemWaitlistEntryState::Left,
            ! $itemOffered => ItemWaitlistEntryState::Closed,
            $this->offerLive($entry) => ItemWaitlistEntryState::Offered,
            default => ItemWaitlistEntryState::Waiting,
        };
    }

    /**
     * Whether an entry holds an offer whose time is ahead.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     */
    public function offerLive(ItemWaitlistEntry $entry): bool
    {
        return $entry->ended_at === null && $entry->offer_expires_at !== null && $entry->offer_expires_at > $this->days->now();
    }

    /**
     * Whether the last offer an entry not ended was given ran out untaken: its time has passed, or it was
     * cleared as missed and no live offer has come since.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     */
    public function offerRanOut(ItemWaitlistEntry $entry): bool
    {
        if ($entry->ended_at !== null || $this->offerLive($entry)) {
            return false;
        }

        return $entry->offer_expires_at !== null || $entry->offers_missed > 0;
    }

    /**
     * The positions in line of some entries: each one's place among the entries of its item not ended,
     * by joining; null for one ended.
     *
     * @param  list<ItemWaitlistEntry>  $entries  The entries.
     * @return array<int, ?int> By the entries' row keys.
     */
    public function positionsOf(array $entries): array
    {
        $positions = [];
        $status = [];
        foreach ($entries as $entry) {
            $positions[$entry->id] = null;
            if ($entry->ended_at === null) {
                $status[$entry->item_id][] = $entry->id;
            }
        }
        foreach ($status as $itemKey => $keys) {
            $line = array_map('intval', ItemWaitlistEntry::query()->where('item_id', $itemKey)->whereNull('ended_at')->where('id', '<=', max($keys))->orderBy('id')->pluck('id')->all());
            $places = array_flip($line);
            foreach ($keys as $key) {
                $positions[$key] = isset($places[$key]) ? $places[$key] + 1 : null;
            }
        }

        return $positions;
    }

    /**
     * How many entries not ended each of some items has.
     *
     * @param  list<int>  $itemKeys  The items' row keys.
     * @return array<int, int> By the items' row keys; an item with none is left out.
     */
    public function lengthsOf(array $itemKeys): array
    {
        if ($itemKeys === []) {
            return [];
        }

        return array_map(static fn (mixed $count): int => (int) $count, ItemWaitlistEntry::query()->whereIn('item_id', $itemKeys)->whereNull('ended_at')
            ->selectRaw('item_id, count(*) as standing')->groupBy('item_id')->pluck('standing', 'item_id')->all());
    }

    /**
     * The units the waitlists of some items ask: one for each entry not ended whose person is in good
     * standing now, at an item that is offered. An entry whose person took the item since it was made, its
     * charge not settled yet, asks none: that unit is held already ({@see notTaken()}).
     *
     * @param  list<Item>  $items  The items.
     * @return array<int, int> By the items' row keys; an item that asks none is left out.
     */
    public function askedOf(array $items): array
    {
        $offered = [];
        foreach ($items as $item) {
            if ($item->offered && $item->numbered) {
                $offered[] = $item->id;
            }
        }
        if ($offered === []) {
            return [];
        }
        $entries = self::notTaken(ItemWaitlistEntry::query()->whereIn('item_id', $offered)->whereNull('ended_at'))->orderBy('id')->get(['id', 'item_id', 'person_id']);
        if ($entries->isEmpty()) {
            return [];
        }
        $good = $this->inGoodStanding(array_values(array_unique(array_map(static fn (ItemWaitlistEntry $entry): int => $entry->person_id, $entries->all()))));
        $asked = [];
        foreach ($entries as $entry) {
            if (isset($good[$entry->person_id])) {
                $asked[$entry->item_id] = ($asked[$entry->item_id] ?? 0) + 1;
            }
        }

        return $asked;
    }

    /**
     * Which of some people are in good standing now.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those in good standing.
     */
    public function inGoodStanding(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        /** @var list<Person> $people */
        $people = array_values(Person::query()->whereIn('id', $personKeys)->orderBy('id')->get()->all());
        $good = [];
        foreach ($this->statuses->getStatusesNow($people) as $personKey => $status) {
            if ($status === MembershipStatus::Good) {
                $good[$personKey] = true;
            }
        }

        return $good;
    }

    /**
     * How many units of an item are neither retired nor held; 0 for an item that hands out no
     * numbered units.
     *
     * @param  Item  $item  The item.
     */
    public function unheld(Item $item): int
    {
        if (! $item->numbered) {
            return 0;
        }
        /** @var list<ItemUnit> $live */
        $live = array_values(ItemUnit::query()->where('item_id', $item->id)->whereNull('retired_at')->orderBy('id')->get()->all());

        return count($live) - count($this->occupancy->getOccupancy($live));
    }

    /**
     * How many units of an item the live offers of its entries hold, leaving one entry out. An entry whose
     * person took the item since it was made holds none: that unit is held already ({@see notTaken()}).
     *
     * @param  Item  $item  The item.
     * @param  ?ItemWaitlistEntry  $except  An entry left out; null for none.
     */
    public function offeredUnits(Item $item, ?ItemWaitlistEntry $except = null): int
    {
        return self::notTaken(ItemWaitlistEntry::query()->where('item_id', $item->id)->whereNull('ended_at'))
            ->where('offer_expires_at', '>', $this->days->now()->format(self::MOMENT_FORMAT))
            ->when($except !== null, static fn (Builder $others): Builder => $others->whereKeyNot($except?->id))->count();
    }

    /**
     * How many units the live offers of each of some items' entries hold, read in one statement, as
     * {@see offeredUnits()} counts them for one.
     *
     * @param  list<int>  $itemKeys  The items' row keys.
     * @return array<int, int> By the items' row keys; an item whose entries hold no live offer is left out.
     */
    public function offeredUnitsOf(array $itemKeys): array
    {
        if ($itemKeys === []) {
            return [];
        }
        $offered = [];
        foreach (self::notTaken(ItemWaitlistEntry::query()->whereIn('item_id', $itemKeys)->whereNull('ended_at'))
            ->where('offer_expires_at', '>', $this->days->now()->format(self::MOMENT_FORMAT))
            ->groupBy('item_id')->selectRaw('item_id, count(*) as offers')->toBase()->get() as $row) {
            $offered[(int) $row->item_id] = (int) $row->offers;
        }

        return $offered;
    }

    /**
     * Leave out of entries those whose person holds a holding of the item, not undone, made since the
     * entry: a take whose charge is not settled yet leaves its entry open, and its unit is counted once,
     * as held, never again as offered or asked.
     *
     * @param  Builder<ItemWaitlistEntry>  $entries  The entries.
     * @return Builder<ItemWaitlistEntry>
     */
    private static function notTaken(Builder $entries): Builder
    {
        return $entries->whereNotExists(static fn (QueryBuilder $taken): QueryBuilder => $taken->selectRaw('1')->from('recurring_items')
            ->whereColumn('recurring_items.item_id', 'item_waitlist_entries.item_id')
            ->whereColumn('recurring_items.holder_person_id', 'item_waitlist_entries.person_id')
            ->whereNull('recurring_items.undone_at')
            ->whereColumn('recurring_items.created_at', '>=', 'item_waitlist_entries.created_at'));
    }

    /**
     * How many units of an item a person may take now: for one whose entry holds a live offer, the units
     * neither retired nor held, less the other live offers; for anyone else, those less the units the
     * waitlist asks. Never below none.
     *
     * @param  Item  $item  The item.
     * @param  ?ItemWaitlistEntry  $entry  The person's entry not ended at the item; null for none.
     */
    public function freeFor(Item $item, ?ItemWaitlistEntry $entry): int
    {
        $unheld = $this->unheld($item);
        $held = $entry !== null && $this->offerLive($entry) ? $this->offeredUnits($item, $entry) : ($this->askedOf([$item])[$item->id] ?? 0);

        return max(0, $unheld - $held);
    }

    /**
     * The entry not ended a person holds at an item; null for none.
     *
     * @param  Item  $item  The item.
     * @param  Person  $person  The person.
     * @param  bool  $forUpdate  Whether to lock its row.
     */
    public function standingOf(Item $item, Person $person, bool $forUpdate = false): ?ItemWaitlistEntry
    {
        $query = ItemWaitlistEntry::query()->where('item_id', $item->id)->where('person_id', $person->id)->whereNull('ended_at');

        return ($forUpdate ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * One page of the entries of an item, in line order, or of a person, newest first.
     *
     * @param  ?Item  $item  The item; null for a person's.
     * @param  ?Person  $person  The person; null for an item's.
     * @param  ?ItemWaitlistEntryState  $state  Only entries in this state; null for all.
     * @param  PageRequest  $page  The page.
     * @return Page<ItemWaitlistEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Item $item, ?Person $person, ?ItemWaitlistEntryState $state, PageRequest $page): Page|Refusal
    {
        $query = ItemWaitlistEntry::query();
        $query = $item !== null ? $query->where('item_id', $item->id)->orderBy('id') : $query->where('person_id', $person?->id)->orderByDesc('id');
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        $closed = Item::query()->where('offered', false)->select('id');
        match ($state) {
            null => null,
            ItemWaitlistEntryState::Accepted => $query->where('ended_as', ItemWaitlistEntryEnd::Accepted->value),
            ItemWaitlistEntryState::Left => $query->where('ended_as', ItemWaitlistEntryEnd::Left->value),
            ItemWaitlistEntryState::Closed => $query->whereNull('ended_at')->whereIn('item_id', $closed),
            ItemWaitlistEntryState::Offered => $query->whereNull('ended_at')->whereNotIn('item_id', $closed)->where('offer_expires_at', '>', $now),
            ItemWaitlistEntryState::Waiting => $query->whereNull('ended_at')->whereNotIn('item_id', $closed)->where(static function (Builder $waiting) use ($now): void {
                $waiting->whereNull('offer_expires_at')->orWhere('offer_expires_at', '<=', $now);
            }),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<ItemWaitlistEntry>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
