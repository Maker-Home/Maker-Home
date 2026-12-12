<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ItemWaitlists;

use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\ItemWaitlists\JoinItemWaitlistRequest;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntry;
use App\Models\Items\Item;
use App\Models\People\Person;
use App\Services\Items\Items;
use App\Services\Items\ItemWaitlistResources;
use App\Services\Items\ItemWaitlists;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Refusal;

/**
 * Join the waitlist of an extra item for a person (docs/design.md SVC-10): the portal's Items page
 * calls it when every unit of an item is taken, for the member or for the person they pay for. The person
 * is offered the next unit that frees, in order of joining, and told; until then the units the waitlist
 * asks are free to nobody else. An entry that stands for the person at the item is answered as it is,
 * so a repeat joins once. It makes no holding and no invoice.
 */
final readonly class JoinItemWaitlist
{
    /**
     * @param  ItemWaitlists  $waitlists  Joins it.
     * @param  ItemWaitlistResources  $resources  The answer.
     */
    public function __construct(
        private ItemWaitlists $waitlists,
        private ItemWaitlistResources $resources,
    ) {}

    /**
     * Join it.
     *
     * @param  JoinItemWaitlistRequest  $request  The item.
     * @param  Person  $personId  The person who will wait.
     * @return ItemWaitlistEntry|Refusal A refusal: `unknownReference` naming `itemId` for an item
     *                                   that is not on file or not offered, or one only admins give;
     *                                   `itemNotNumbered` for an item with no numbered units;
     *                                   `notInGoodStanding` for a person not in good standing;
     *                                   `itemNotFull` while a unit is free to them.
     */
    public function __invoke(JoinItemWaitlistRequest $request, Person $personId): ItemWaitlistEntry|Refusal
    {
        $item = InputRecords::of($request)->one('itemId', Item::class);
        if ($item === null) {
            return ResolveInputIds::unknown('itemId');
        }
        $joined = $this->waitlists->join($item, $personId);

        return $joined instanceof Refusal ? $joined : $this->resources->one($joined, Caller::of($request));
    }
}
