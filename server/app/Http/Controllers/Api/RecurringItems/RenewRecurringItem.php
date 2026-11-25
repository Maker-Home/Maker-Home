<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\RecurringItems\RenewRecurringItemRequest;
use App\Http\Resources\RecurringItems\ItemTaken;
use App\Models\Items\RecurringItem as RecurringItemRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\Items\RenewalCharges;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Items\RecurringItemView;
use App\Support\Refusal;

/**
 * Renew a holding of an extra item that is in grace or has expired (docs/design.md SVC-4, SVC-11,
 * PAY-33), as when a unit included with a plan is no longer included and its member keeps it by paying:
 * its holder renews it, or the person who pays for it, and nobody else. Where the holder has room under
 * the item's included units today, it is covered again without charge. Otherwise its first part of a
 * term, from today to the day before its next billing day, is charged as a take's is, at its own price
 * and amount, to the saved method of the person who pays for it, and once that is paid it is a paid
 * holding the billing schedule renews with the dues. The answer is the holding and its charge, not yet
 * settled, which the client reads until it is. Should the charge fail or be dropped, nothing changes but
 * its line, which is voided.
 *
 * A holder who does not pay for it orders the charge only where they hold the permission to charge every
 * record and their roles manage the matter of its line, as for a take (PAY-19), so a member of a household
 * who does not pay for it renews nothing that costs money by themselves. A holding that is active, or
 * whose last line is still open, is `recurringItemStillRuns`; one undone, asked to end or whose unit was
 * found empty is `recurringItemEnded`; a donation is not renewed, `recurringItemNotRenewable`. While a charge for the same item and holder is not settled, it is
 * `paymentUnderWay` (PAY-16). It is refused without an `Idempotency-Key` (API-4). A renewal sends the total
 * its read gave the caller, `expectedTotal`, 0 where it is free, and where what it would charge now is not
 * that amount it is refused `priceChanged` with the new total, and nothing is written or charged.
 */
final readonly class RenewRecurringItem
{
    /**
     * @param  RecurringItems  $holdings  Renews it.
     * @param  RecurringItemReader  $reader  The holding read whole.
     * @param  RecurringItemAnswers  $answers  The answer.
     * @param  PermissionAnswer  $permissions  Whether the caller may see who pays.
     * @param  RenewalCharges  $charges  Whether the caller may order its charge.
     * @param  ActedByCaller  $actors  Who renews it.
     * @param  KeyColumns  $keyColumns  Whether a charge keeps the key yet.
     */
    public function __construct(
        private RecurringItems $holdings,
        private RecurringItemReader $reader,
        private RecurringItemAnswers $answers,
        private PermissionAnswer $permissions,
        private RenewalCharges $charges,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Renew it.
     *
     * @param  RenewRecurringItemRequest  $request  The amount the caller was shown.
     * @param  RecurringItemRecord  $recurringItemId  The holding the path names.
     * @return ItemTaken|Refusal A refusal: `noCredential` for a caller who is neither a person nor a key;
     *                           `unavailable` for a key while the update that keeps it has not run;
     *                           `recurringItemStillRuns`; `recurringItemEnded`; `recurringItemNotRenewable`
     *                           for a donation; `paymentUnderWay`;
     *                           `notInGoodStanding` for the holder's or the payer's own call where the
     *                           holder is not in good standing; `permissionMissing` for a caller who does
     *                           not pay and may not charge every record, or the matter of its line, where
     *                           it would charge; `priceChanged`, with the total, where what it would
     *                           charge is not `expectedTotal`; what the price quote, the ledger and the
     *                           charger refuse, `noSavedMethod` among them.
     */
    public function __invoke(RenewRecurringItemRequest $request, RecurringItemRecord $recurringItemId): ItemTaken|Refusal
    {
        $caller = Caller::of($request);
        $actor = $this->actors->of($caller);
        if ($actor === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($actor, 'renew items', ['charges.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $view = $this->reader->view($recurringItemId);
        $shownPayerKey = in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $view->payer->publicId()), true) ? $view->payer->id : null;
        // Who may charge is asked under the renewal's locks, of the payer read there.
        $renewed = $this->holdings->renew($recurringItemId, $actor, $shownPayerKey, fn (RecurringItemView $locked): ?Refusal => $this->charges->refusal($caller, $locked), $request->expectedTotal());

        return $renewed instanceof Refusal ? $renewed : $this->answers->taken($renewed, $caller);
    }
}
