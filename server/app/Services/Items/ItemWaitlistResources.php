<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Items\ItemSummary;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntry as ItemWaitlistEntryResource;
use App\Http\Resources\Reference;
use App\Models\Items\Item;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * The answers of the waitlists' operations: each entry read with its item, its person, where it stands,
 * its position and the holding it opened, a page read together, one query for each type of fact. How many
 * offers an entry let run out is given only to a caller who may list the holdings of items. Which of it
 * a caller is given beyond that is the answer writer's, by the visibility class of its person.
 */
final readonly class ItemWaitlistResources
{
    /**
     * @param  ItemWaitlistReader  $reader  Where each entry stands, and its position.
     * @param  Authorizer  $permissions  Whether the caller may list the holdings of items.
     */
    public function __construct(
        private ItemWaitlistReader $reader,
        private Authorizer $permissions,
    ) {}

    /**
     * The answers for entries, in the order given.
     *
     * @param  list<ItemWaitlistEntry>  $entries  The entries.
     * @param  Caller  $caller  Who is calling.
     * @return list<ItemWaitlistEntryResource>
     */
    public function of(array $entries, Caller $caller): array
    {
        if ($entries === []) {
            return [];
        }
        $managed = $this->permissions->checkAllRecords($caller, Permission::MembersItemWaitlistEntryView) === true;
        /** @var array<int, Item> $items */
        $items = Item::query()->whereIn('id', array_unique(array_map(static fn (ItemWaitlistEntry $entry): int => $entry->item_id, $entries)))->get()->keyBy('id')->all();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereIn('id', array_unique(array_map(static fn (ItemWaitlistEntry $entry): int => $entry->person_id, $entries)))->get()->keyBy('id')->all();
        $holdingKeys = array_values(array_filter(array_map(static fn (ItemWaitlistEntry $entry): ?int => $entry->recurring_item_id, $entries), static fn (?int $key): bool => $key !== null));
        /** @var array<int, RecurringItem> $holdings */
        $holdings = $holdingKeys === [] ? [] : RecurringItem::query()->whereIn('id', $holdingKeys)->get()->keyBy('id')->all();
        $positions = $this->reader->positionsOf($entries);

        return array_map(function (ItemWaitlistEntry $entry) use ($items, $people, $holdings, $positions, $managed): ItemWaitlistEntryResource {
            $item = $items[$entry->item_id];

            return new ItemWaitlistEntryResource(
                $entry->publicId(),
                ItemSummary::of($item),
                Reference::of($people[$entry->person_id]),
                $this->reader->stateOf($entry, $item->offered),
                $positions[$entry->id] ?? null,
                $this->reader->offerLive($entry) ? $entry->offer_expires_at : null,
                $entry->created_at,
                $entry->ended_at,
                $entry->recurring_item_id === null ? null : $holdings[$entry->recurring_item_id]->publicId(),
                $managed ? $entry->offers_missed : null,
            );
        }, $entries);
    }

    /**
     * The answer for one entry.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     * @param  Caller  $caller  Who is calling.
     */
    public function one(ItemWaitlistEntry $entry, Caller $caller): ItemWaitlistEntryResource
    {
        return $this->of([$entry], $caller)[0];
    }
}
