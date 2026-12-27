<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemInclude;
use App\Enums\Items\ItemTakenBy;
use App\Http\Requests\Items\ItemFields;
use App\Models\Items\Item as ItemRecord;
use App\Models\Items\ItemPrice as ItemPriceRecord;
use App\Services\Items\ItemPictures;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\Items\IncludedWith;
use App\Support\PublicId;

/**
 * An item of the Store, as the API gives it (SVC-1, SVC-3, SVC-13, PAY-67):
 * its description, whether it is a donation, the prices it is offered at, its pictures, who may take it, its grace, the tax class its lines are set apart in, and for an item that
 * hands out numbered units how many it has, how many are free, how many stand in each state and how many people wait for one. A unit
 * is free while it is neither retired, held nor asked by the item's waitlist, and the units of it included
 * without charge (SVC-11). A caller who may not manage items is given only an offered item, with only the
 * prices it is offered at and never its tax class or its included units. Its units themselves, and where each is, are listed
 * under a permission of their own.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Wood shop locker', 'description' => 'A shared locker in the wood shop, big enough for a toolbox.', 'donation' => false, 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 604800, 'clearDays' => 14, 'taxClassKey' => 'standard', 'offered' => true, 'shownInStore' => true, 'units' => 24, 'freeUnits' => 3, 'waitlistLength' => 0, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z', 'includable' => ['units', 'waitlistEntries'], 'includeWaiting' => []])]
final readonly class Item
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  string  $name  What it is called.
     * @param  ?string  $description  What it is; null for none.
     * @param  bool  $donation  Whether it is a donation, whose every line is of the type `donation`; never
     *                          changes.
     * @param  bool  $numbered  Whether it hands out numbered units, so that it is limited to them; never
     *                          changes.
     * @param  ItemTakenBy  $takenBy  Who may take it.
     * @param  int  $gracePeriodSeconds  How long past the last paid day a holding of it is in grace.
     * @param  int  $clearDays  How many days the holder of a unit has to clear it once the holding ends or
     *                          expires (SVC-15).
     * @param  ?string  $taxClassKey  The key of the tax class its lines are set apart in. Left out where its
     *                                lines are in the class of the type of line `itemTerm`, and always to
     *                                a caller who may not manage items.
     * @param  bool  $offered  Whether it may be taken now.
     * @param  bool  $shownInStore  Whether the Store shows it: one not shown is in no list of the Store but
     *                              where the list is kept to a program that lists it,
     *                              and is read by its own id (SVC-13).
     * @param  list<ItemPrice>  $prices  The prices it is offered at now, once first, then monthly: a price taken
     *                                   off is read through the recurring item that names it, and in listItemPrices.
     * @param  list<ItemPicture>  $pictures  Its pictures, in the order the admin set, the first the one
     *                                       the Store shows; empty where it has none.
     * @param  ?int  $units  How many units it has that are not retired; null for an item that hands out
     *                       no numbered units.
     * @param  ?int  $freeUnits  How many of those may be taken now: neither retired nor held, less one for
     *                           each person on its waitlist in good standing; null for an item that hands
     *                           out no numbered units.
     * @param  ?int  $waitlistLength  How many people are on its waitlist, offered a unit or waiting; null for a
     *                                item that hands out no numbered units.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?list<ItemIncludedUnit>  $includedUnits  The units of it included without charge, each with
     *                                                  what they are included with, in the order the rows
     *                                                  were made, only those offered; empty where none are.
     *                                                  Given only to a caller who may manage items.
     * @param  ?ItemUnitsByState  $unitsByState  How many of its units stand in each state today, retired ones
     *                                           included (SVC-14); null for an item that hands out no numbered
     *                                           units. Given only to a caller who may list its units.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<ItemInclude>  $includable  Every include this caller may be given for this item, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<ItemInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (API-25). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?string $description,
        public bool $donation,
        public bool $numbered,
        public ItemTakenBy $takenBy,
        public int $gracePeriodSeconds,
        public int $clearDays,
        #[MayBeLeftOut] public ?string $taxClassKey,
        public bool $offered,
        public bool $shownInStore,
        #[AtMost(ItemFields::MOST_PRICES)] public array $prices,
        #[AtMost(ItemPictures::MOST)] public array $pictures,
        #[Derived] public ?int $units,
        #[Derived] public ?int $freeUnits,
        #[Derived] public ?int $waitlistLength,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[ShownWith(Permission::MembersItemEdit)] #[AtMost(ItemFields::MOST_INCLUDED_UNITS)] public ?array $includedUnits = null,
        #[ShownWith(Permission::MembersItemUnitView)] #[Derived] public ?ItemUnitsByState $unitsByState = null,
        /** @var array<string, object> */
        #[IncludeDependent(ItemInclude::class)] public ?array $included = null,
        /** @var list<ItemInclude> */
        #[IncludeDependent(ItemInclude::class)] public ?array $includable = null,
        /** @var list<ItemInclude> */
        #[IncludeDependent(ItemInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The item with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of an item among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<ItemInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof ItemInclude));
    }

    /**
     * The answer for an item.
     *
     * @param  ItemRecord  $item  The item, saved.
     * @param  list<ItemPriceRecord>  $terms  The prices it is answered with, once first, then monthly.
     * @param  ?array{units: int, free: int, waiting: int}  $counts  Its units not retired, those free and
     *                                                               the people on its waitlist; null for a
     *                                                               item that hands out no numbered units.
     * @param  bool  $whole  Whether the caller may manage items, and so is told its tax class.
     * @param  list<ItemPicture>  $pictures  Its pictures in order, each with the URL of its read.
     * @param  list<IncludedWith>  $included  Its included units in order; given only where it is whole.
     * @param  array<int, bool>  $savesMethods  For each price offered whose checkout is answered, by its row
     *                                          key, whether a purchase at it by the caller saves the card
     *                                          entered; empty where the answer says nothing of checkouts.
     * @param  ?ItemUnitsByState  $unitsByState  How many of its units stand in each state today; null for an
     *                                           item that hands out no numbered units.
     */
    public static function of(ItemRecord $item, array $terms, ?array $counts, bool $whole, array $pictures, array $included = [], array $savesMethods = [], ?ItemUnitsByState $unitsByState = null): self
    {
        return new self(
            $item->publicId(),
            $item->name,
            $item->description,
            $item->donation,
            $item->numbered,
            $item->taken_by,
            $item->grace_period_seconds,
            $item->clear_days,
            $whole ? $item->tax_class_key : null,
            $item->offered,
            $item->shown_in_store,
            array_map(static fn (ItemPriceRecord $term): ItemPrice => ItemPrice::of($term, $savesMethods[$term->id] ?? null), $terms),
            $pictures,
            $counts['units'] ?? null,
            $counts['free'] ?? null,
            $counts['waiting'] ?? null,
            $item->created_at,
            $item->updated_at,
            $whole ? array_map(ItemIncludedUnit::of(...), $included) : null,
            $unitsByState,
        );
    }
}
