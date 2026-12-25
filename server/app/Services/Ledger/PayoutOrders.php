<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Enums\Ledger\LedgerPayoutOrderState;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Ledger\PayoutOrderView;

/**
 * Where an order to pay credit out stands (PAY-41): confirmed once a confirmation names it;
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
        return $this->views([$order])[0];
    }

    /**
     * Some orders as read, in their order, as {@see view()} reads one: their payers, confirmations, admins and
     * integration keys read once for them all, so a page of orders costs what a page of one does (API-5).
     *
     * @param  list<CreditPayoutOrder>  $orders  The orders.
     * @return list<?PayoutOrderView> Null for an order whose payer, or the admin or the integration key that ordered it, is not on file.
     */
    public function views(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $payers = $this->reader->payersOf($orders);
        $payouts = $this->reader->payoutsOf($orders);
        $people = $this->reader->personIds([...array_map(static fn (CreditPayoutOrder $order): ?int => $order->ordered_by_person_id, $orders), ...array_map(static fn (CreditPayout $payout): ?int => $payout->confirmed_by_person_id, array_values($payouts))]);
        $keys = $this->integrationKeys->referencesOf([...array_map(static fn (CreditPayoutOrder $order): ?int => $order->ordered_by_integration_key_id, $orders), ...array_map(static fn (CreditPayout $payout): ?int => $payout->confirmed_by_integration_key_id, array_values($payouts))]);
        $views = [];
        foreach ($orders as $order) {
            $payer = $payers[$order->id] ?? null;
            $orderedBy = $order->ordered_by_person_id === null ? null : $people[$order->ordered_by_person_id] ?? null;
            $orderedByKey = $order->ordered_by_integration_key_id === null ? null : $keys[$order->ordered_by_integration_key_id] ?? null;
            if ($payer === null || ($orderedBy === null && $orderedByKey === null)) {
                $views[] = null;

                continue;
            }
            $payout = $payouts[$order->id] ?? null;
            $state = match (true) {
                $payout !== null => LedgerPayoutOrderState::Confirmed,
                $this->ledger->payoutOrderHasLapsed($order) => LedgerPayoutOrderState::Lapsed,
                default => LedgerPayoutOrderState::Waiting,
            };
            $confirmedBy = $payout === null || $payout->confirmed_by_person_id === null ? null : $people[$payout->confirmed_by_person_id] ?? null;
            $confirmedByKey = $payout === null || $payout->confirmed_by_integration_key_id === null ? null : $keys[$payout->confirmed_by_integration_key_id] ?? null;
            $views[] = new PayoutOrderView($order, $payer, $orderedBy, $orderedByKey, $payout, $confirmedBy, $confirmedByKey, $state);
        }

        return $views;
    }
}
