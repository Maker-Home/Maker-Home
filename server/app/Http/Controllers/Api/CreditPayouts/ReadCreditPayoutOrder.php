<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CreditPayouts;

use App\Http\Resources\Ledger\LedgerPayoutOrder;
use App\Models\Ledger\CreditPayoutOrder;
use App\Services\Ledger\PayoutOrders;

/**
 * Read one order to pay credit out (docs/design.md PAY-41): its amount, how it is paid, its payer, and
 * where it stands, confirmed, waiting, or lapsed once it has waited longer than an order may, worked out
 * when it is read. It is how an admin finds an order whose answer was lost. It names its payer whole and is
 * their money, so a payer the caller may not be given is refused, as an id that names nothing is (R129).
 */
final readonly class ReadCreditPayoutOrder
{
    /**
     * @param  PayoutOrders  $orders  The order as read, with where it stands.
     */
    public function __construct(private PayoutOrders $orders) {}

    /**
     * The order.
     *
     * @param  CreditPayoutOrder  $creditPayoutOrderId  The order the path named.
     *
     * @throws \LogicException When the order's payer or the admin who ordered it is not on file, which a
     *                         merge, the only way a person goes, never leaves.
     */
    public function __invoke(CreditPayoutOrder $creditPayoutOrderId): LedgerPayoutOrder
    {
        $view = $this->orders->view($creditPayoutOrderId);
        if ($view === null) {
            throw new \LogicException('An order names its payer and its admin, both on file.');
        }

        return LedgerPayoutOrder::of($view);
    }
}
