<?php

declare(strict_types=1);

namespace App\Http\Resources\ItemWaitlists;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\ItemWaitlistEntryState;
use App\Http\Resources\Items\ItemSummary;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * An entry on the waitlist of an item, as the API gives it (SVC-10): the item,
 * the person, where it stands and its position in line, the offer it holds, and how it ended with the
 * holding taking the item opened. To a caller who may list the holdings of items, also how many
 * offers it let run out. It is its person's account, given only to a caller who may see that class of the
 * person (SEC-10). Its state and its position are worked out when asked.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'waiting', 'position' => 2, 'offerExpiresAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'endedAt' => null, 'recurringItemId' => null, 'offersMissed' => 0])]
final readonly class ItemWaitlistEntry implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The entry's id.
     * @param  ItemSummary  $item  The item it waits for.
     * @param  Reference  $person  Whose it is.
     * @param  ItemWaitlistEntryState  $state  Where it stands, by the first that fits: accepted or left, as it ended; closed, where the item is not offered now; offered, while its offer's time is ahead; waiting.
     * @param  ?int  $position  Its place among the entries of its item not ended, by joining, the first being 1; null once it has ended.
     * @param  ?\DateTimeInterface  $offerExpiresAt  Until when a unit is held for it; null while none is offered.
     * @param  \DateTimeInterface  $createdAt  When it was made, which sets its place in line.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it stands.
     * @param  ?PublicId  $recurringItemId  The holding its person opened by taking the item; null for none.
     * @param  ?int  $offersMissed  How many offers it let run out, for a caller who may list the holdings of items; null for any other caller, since no field attribute declares that permission.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ItemSummary $item,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public ItemWaitlistEntryState $state,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public ?int $position,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $offerExpiresAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $endedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $recurringItemId,
        #[Visibility(VisibilityClass::Account)] #[Derived] public ?int $offersMissed,
    ) {}

    /**
     * The person it belongs to.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->person->id;
    }
}
