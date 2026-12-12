<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ItemWaitlists;

use App\Http\Resources\ItemWaitlists\ItemWaitlistEntry;
use App\Models\Items\ItemWaitlistEntry as ItemWaitlistEntryRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Items\ItemWaitlistResources;
use App\Services\Items\ItemWaitlists;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Leave the waitlist of an extra item (docs/design.md SVC-10): the portal's Leave the waitlist and No
 * thanks, and the admin's Delete on an item's waitlist, call it. The entry ends as left. With a unit
 * offered this declines it, and the unit is offered on at once. One ended is answered as it stands.
 *
 * An integration key given the permission removes any entry as an admin does, and the entry records the
 * key as who ended it (API-22). Until the migration that keeps the key has run, a key is refused as
 * unavailable.
 */
final readonly class LeaveItemWaitlist
{
    /**
     * @param  ItemWaitlists  $waitlists  Leaves it.
     * @param  ItemWaitlistResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who leaves it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the entry keeps the key yet.
     */
    public function __construct(
        private ItemWaitlists $waitlists,
        private ItemWaitlistResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Leave it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ItemWaitlistEntryRecord  $itemWaitlistEntryId  The entry the path names.
     * @return ItemWaitlistEntry|Refusal A refusal with code `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(Request $request, ItemWaitlistEntryRecord $itemWaitlistEntryId): ItemWaitlistEntry|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'remove people from an item\'s waitlist', ['item_waitlist_entries.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }

        return $this->resources->one($this->waitlists->leave($itemWaitlistEntryId, $by), $caller);
    }
}
