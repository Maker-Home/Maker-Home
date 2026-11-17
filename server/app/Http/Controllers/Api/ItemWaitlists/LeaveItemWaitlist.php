<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ItemWaitlists;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntry;
use App\Models\Items\ItemWaitlistEntry as ItemWaitlistEntryRecord;
use App\Services\Items\ItemWaitlistAnswers;
use App\Services\Items\ItemWaitlists;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Leave the waitlist of an extra item (docs/design.md SVC-10): the portal's Leave the waitlist and No
 * thanks, and the admin's Delete on an item's waitlist, call it. The entry ends as left. With a unit
 * offered this declines it, and the unit is offered on at once. One ended is answered as it stands.
 */
final readonly class LeaveItemWaitlist
{
    /**
     * @param  ItemWaitlists  $waitlists  Leaves it.
     * @param  ItemWaitlistAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who leaves it.
     */
    public function __construct(
        private ItemWaitlists $waitlists,
        private ItemWaitlistAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Leave it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ItemWaitlistEntryRecord  $itemWaitlistEntryId  The entry the path names.
     */
    public function __invoke(Request $request, ItemWaitlistEntryRecord $itemWaitlistEntryId): ItemWaitlistEntry
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);

        return $this->answers->one($this->waitlists->leave($itemWaitlistEntryId, $by), $caller);
    }
}
