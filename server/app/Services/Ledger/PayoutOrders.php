<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Enums\Ledger\LedgerPayoutOrderState;
use App\Models\Ledger\CreditPayoutOrder;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Ledger\PayoutOrderView;

/**
 * Where an order to pay credit out stands (docs/design.md PAY-41): confirmed once a confirmation names it;
 * otherwise lapsed once the ledger's writer says it has ({@see Ledger::payoutOrderHasLapsed()}, the one
 * decider, which the confirming write asks too), and waiting until then. Nothing is stored.
 */
final readonly class PayoutOrders
{
    /**
     * @param  LedgerReader  $reader  The order's confirmation and its people.
     * @param  Ledger  $ledger  Whether an order has lapsed.
     * @param  IntegrationKeyService  $integrationKeys  The integration key that ordered or confirmed one.
     */
    public function __construct(
        private LedgerReader $reader,
        private Ledger $ledger,
        private IntegrationKeyService $integrationKeys,
    ) {}

    /**
     * An order as read, with where it stands now; null where its payer, or the admin or the integration key
     * that ordered it, is not on file.
     *
     * @param  CreditPayoutOrder  $order  The order.
     */
    public function view(CreditPayoutOrder $order): ?PayoutOrderView
    {
        $payer = $this->reader->payerOf($order);
        $orderedBy = $this->reader->personId($order->ordered_by_person_id);
        $orderedByKey = $this->integrationKeys->referenceOf($order->ordered_by_integration_key_id);
        if ($payer === null || ($orderedBy === null && $orderedByKey === null)) {
            return null;
        }
        $payout = $this->reader->payoutOf($order);
        $state = match (true) {
            $payout !== null => LedgerPayoutOrderState::Confirmed,
            $this->ledger->payoutOrderHasLapsed($order) => LedgerPayoutOrderState::Lapsed,
            default => LedgerPayoutOrderState::Waiting,
        };

        return new PayoutOrderView($order, $payer, $orderedBy, $orderedByKey, $payout, $this->reader->personId($payout?->confirmed_by_person_id), $this->integrationKeys->referenceOf($payout?->confirmed_by_integration_key_id), $state);
    }
}
