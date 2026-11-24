<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CreditPayouts;

use App\Http\Requests\CreditPayouts\OrderCreditPayoutRequest;
use App\Http\Resources\Ledger\LedgerPayoutOrder;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PayoutOrders;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Order a person's credit paid out to them outside the system (docs/design.md PAY-41): an amount of what
 * they have in credit, and how it is paid. Nothing is written to the ledger: the credit is spent when the
 * payout is confirmed, by a second call that asks for a reauthentication naming the amount and the person
 * (SEC-59). A payout names the admin who ordered it, or the integration key given the permission that
 * ordered it (API-22); until the migration that keeps the key has run, a key is refused as unavailable. It
 * takes an `Idempotency-Key`, so a second press orders no second payout (API-4).
 */
final readonly class OrderCreditPayout
{
    /**
     * @param  Ledger  $ledger  Writes the order.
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
     * Order it.
     *
     * @param  OrderCreditPayoutRequest  $request  The amount, the way it is paid and the note.
     * @param  Person  $personId  The person the path named.
     * @return LedgerPayoutOrder|Refusal A refusal with code `notEnoughCredit` for more than the person has
     *                                   in credit, or `currencyRefused` for an amount in another currency
     *                                   than the organization's; `noCredential` for a caller who is neither a
     *                                   person on file nor a key; `unavailable` for a key while the update
     *                                   that keeps it has not run.
     *
     * @throws \LogicException When the order just written cannot be read back.
     */
    public function __invoke(OrderCreditPayoutRequest $request, Person $personId): LedgerPayoutOrder|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'order credit payouts', ['credit_payout_orders.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $order = $this->ledger->orderPayout($personId, $request->amount(), $request->howPaid(), $request->note(), $by);
        if ($order instanceof Refusal) {
            return $order;
        }

        $view = $this->orders->view($order);
        if ($view === null) {
            throw new \LogicException('An order just written names its payer and who ordered it, both on file.');
        }

        return LedgerPayoutOrder::of($view);
    }
}
