<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Ledger\OrderCreditPayoutRequest;
use App\Http\Resources\Ledger\LedgerPayoutOrder;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PayoutOrders;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Order a person's credit paid out to them outside the system (docs/design.md PAY-41): an amount of what
 * they have in credit, and how it is paid. Nothing is written to the ledger: the credit is spent when the
 * payout is confirmed, by a second call that asks for a reauthentication naming the amount and the person
 * (SEC-59). A payout names the admin who ordered it, so `money.credit.payOut` is for a person only
 * (PRM-14). It takes an `Idempotency-Key`, so a second press orders no second payout (API-4).
 */
final readonly class OrderCreditPayout
{
    /**
     * @param  Ledger  $ledger  Writes the order.
     * @param  PersonRecords  $people  The admin.
     * @param  PayoutOrders  $orders  The order as read, with where it stands.
     */
    public function __construct(
        private Ledger $ledger,
        private PersonRecords $people,
        private PayoutOrders $orders,
    ) {}

    /**
     * Order it.
     *
     * @param  OrderCreditPayoutRequest  $request  The amount, the way it is paid and the note.
     * @param  Person  $personId  The person the path named.
     * @return LedgerPayoutOrder|Refusal A refusal with code `notEnoughCredit` for more than the person has
     *                                   in credit, or `currencyRefused` for an amount in another currency
     *                                   than the organization's.
     *
     * @throws \LogicException When the caller names no person on file, which a permission for a person only
     *                         never lets through, or the order just written cannot be read back.
     */
    public function __invoke(OrderCreditPayoutRequest $request, Person $personId): LedgerPayoutOrder|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('money.credit.payOut is for a person only, and the caller is a person on file.');
        }
        $order = $this->ledger->orderPayout($personId, $request->amount(), $request->howPaid(), $request->note(), $by);
        if ($order instanceof Refusal) {
            return $order;
        }

        $view = $this->orders->view($order);
        if ($view === null) {
            throw new \LogicException('An order just written names its payer and its admin, both on file.');
        }

        return LedgerPayoutOrder::of($view);
    }
}
