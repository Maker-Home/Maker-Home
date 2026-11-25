<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\RecurringItems\AssignItemRequest;
use App\Http\Resources\RecurringItems\ItemTaken;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Items\ItemAssignments;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItems;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Items\ItemTake;
use App\Support\Refusal;

/**
 * Assign an extra item to a person (docs/design.md SVC-2, SVC-3, D197): an admin gives it, an item
 * only admins give among them, to anyone, in good standing or not. Where the item has numbered units
 * the first free one is held at once. Charged, the days up to the day before the next billing day are
 * charged to the saved method of the person who pays for the holder, the charge recorded under the admin
 * or the key,
 * who holds the permission to charge every record; given without charge, with the reason, the first part
 * of a term is recorded as given, under the permission to waive an amount; its later terms are billed as
 * any other. The answer is the holding and its charge, or none. While the charge an earlier take or
 * assignment of the same item for the same person ordered is not settled, an assignment that would charge
 * is refused as `paymentUnderWay`, and nothing is charged (PAY-16). It is sent the amount its preview,
 * `previewItemAssignment`, gave the caller, and where what it would charge, worked out under the item's lock
 * and the payer's, is not that amount, it is refused as `priceChanged` and nothing is written (PAY-16).
 *
 * A person who does not exist, or whom the caller may not be given, is `unknownReference`, exactly as one
 * not on file, before anything is written (R129, SEC-10). It asks a recent reauthentication, and is refused without
 * an `Idempotency-Key` (API-4).
 *
 * An integration key given the permission assigns an item as an admin does, and the holding and its charge
 * record the key as who did it (API-22). Until the migrations that keep the key have run, a key is refused
 * as unavailable.
 */
final readonly class AssignItem
{
    /**
     * @param  ItemAssignments  $assignments  The person, the term and the price, as the preview finds them.
     * @param  RecurringItems  $holdings  Assigns it.
     * @param  RecurringItemAnswers  $answers  The answer.
     * @param  PermissionAnswer  $permissions  Whether the admin may see the payer's name.
     * @param  ActedByCaller  $actors  Who assigns it: the admin, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a holding and a charge keep the key yet.
     */
    public function __construct(
        private ItemAssignments $assignments,
        private RecurringItems $holdings,
        private RecurringItemAnswers $answers,
        private PermissionAnswer $permissions,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Assign it.
     *
     * @param  AssignItemRequest  $request  The person, the term, whether it is given without charge, with why,
     *                                      and the amount the caller was shown.
     * @return ItemTaken|Refusal A refusal: `noCredential` for a caller who is neither a person nor a key;
     *                           `unavailable` for a key while the update that keeps it has
     *                           not run; `unknownReference` for a person or a term not on file,
     *                           or a term or an item not offered; `noUnitFree` where every unit
     *                           is taken; `permissionMissing` where the admin may not charge every
     *                           record, or for one given without charge, waive an amount;
     *                           `paymentUnderWay` while an earlier take's charge for the same item and
     *                           person is not settled; `priceChanged` where what it would charge is not
     *                           the amount the caller was shown; what the
     *                           price quote, the ledger and the charger refuse, `noSavedMethod`
     *                           among them.
     */
    public function __invoke(AssignItemRequest $request): ItemTaken|Refusal
    {
        $caller = Caller::of($request);
        $actor = $this->actors->of($caller);
        if ($actor === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($actor, 'assign items', ['recurring_items.assigned_by_integration_key_id', 'charges.ordered_by_integration_key_id', 'item_waitlist_entries.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $priced = $this->assignments->price($caller, $request->personId(), $request->itemPriceId(), $request->withoutCharge());
        if ($priced instanceof Refusal) {
            return $priced;
        }
        [$holder, $term, $price] = $priced;
        $shownPayerKey = in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $price->payer->publicId()), true) ? $price->payer->id : null;
        // The permission to charge is asked again under the item's lock, where the assignment comes to charge there.
        $taken = $this->holdings->take(new ItemTake($holder, $term, $actor->person, $request->expectedTotal(), true, $request->withoutCharge(), $request->reason(), shownPayerKey: $shownPayerKey, byKey: $actor->key, notToCharge: fn (Person $payer): ?Refusal => $this->assignments->notToCharge($caller)));

        return $taken instanceof Refusal ? $taken : $this->answers->taken($taken, $caller);
    }
}
