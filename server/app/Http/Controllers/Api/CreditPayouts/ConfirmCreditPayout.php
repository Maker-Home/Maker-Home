<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CreditPayouts;

use App\Http\Resources\Ledger\LedgerPayoutOrder;
use App\Models\Ledger\CreditPayoutOrder;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PayoutOrders;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Confirm that a payout of credit was made (docs/design.md PAY-41, SEC-59): the person's credit is spent by
 * the order's amount. It asks for a standing reauthentication, whose page names the amount and the person, read
 * from the order as stored. An order confirmed before is answered as it stands and spends nothing again.
 * It takes an `Idempotency-Key`, so a second press is answered with the first answer (API-4).
 * An integration key given the permission confirms a payout too, and the confirmation names the key
 * (API-22); until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class ConfirmCreditPayout
{
    /**
     * @param  Ledger  $ledger  Writes the confirmation.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     * @param  PayoutOrders  $orders  The order as read, with where it stands.
     */
    public function __construct(
        private Ledger $ledger,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PayoutOrders $orders,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The call, which names the admin.
     * @param  CreditPayoutOrder  $creditPayoutOrderId  The order the path named.
     * @return LedgerPayoutOrder|Refusal A refusal with code `notEnoughCredit` where the person no longer has
     *                                   the order's amount in credit; `noCredential` for a caller who is neither a
     *                                   person on file nor a key; `unavailable` for a key while the update
     *                                   that keeps it has not run.
     *
     * @throws \LogicException When the order's people are not on file.
     */
    public function __invoke(Request $request, CreditPayoutOrder $creditPayoutOrderId): LedgerPayoutOrder|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'confirm credit payouts', ['credit_payouts.confirmed_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $payout = $this->ledger->confirmPayout($creditPayoutOrderId, $by);
        if ($payout instanceof Refusal) {
            return $payout;
        }
        $view = $this->orders->view($creditPayoutOrderId);
        if ($view === null) {
            throw new \LogicException('An order just confirmed names its people, all on file.');
        }

        return LedgerPayoutOrder::of($view);
    }
}
