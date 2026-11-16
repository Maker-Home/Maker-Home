<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\Ledger\LedgerPayoutOrder;
use App\Models\Ledger\CreditPayoutOrder;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PayoutOrders;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Confirm that a payout of credit was made (docs/design.md PAY-41, SEC-59): the person's credit is spent by
 * the order's amount. It asks for a standing reauthentication, whose page names the amount and the person, read
 * from the order as stored. An order confirmed before is answered as it stands and spends nothing again.
 * It takes an `Idempotency-Key`, so a second press is answered with the first answer (API-4).
 */
final readonly class ConfirmCreditPayout
{
    /**
     * @param  Ledger  $ledger  Writes the confirmation.
     * @param  PersonRecords  $people  The admin.
     * @param  PayoutOrders  $orders  The order as read, with where it stands.
     */
    public function __construct(
        private Ledger $ledger,
        private PersonRecords $people,
        private PayoutOrders $orders,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The call, which names the admin.
     * @param  CreditPayoutOrder  $creditPayoutOrderId  The order the path named.
     * @return LedgerPayoutOrder|Refusal A refusal with code `notEnoughCredit` where the person no longer has
     *                                   the order's amount in credit.
     *
     * @throws \LogicException When the caller names no person on file, which a permission for a person only
     *                         never lets through, or the order's people are not on file.
     */
    public function __invoke(Request $request, CreditPayoutOrder $creditPayoutOrderId): LedgerPayoutOrder|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('money.credit.payOut is for a person only, and the caller is a person on file.');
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
