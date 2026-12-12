<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\PayerVisibility;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;

/**
 * The words the reauthentication's page gives an order to give money back (docs/design.md SEC-59, SEC-10,
 * R129): its amount and the person it goes back to, for a person who may refund that payment and may be
 * given its payer's name and money. For anyone else, and for an id that names no order, there are none, so
 * the page names the order by its id either way ({@see ReauthenticationWords}).
 */
final readonly class RefundReauthenticationWords
{
    /**
     * @param  RefundOrders  $orders  The order.
     * @param  Authorizer  $permissions  Whether the person may confirm it.
     * @param  PayerVisibility  $visibility  Whether they may be given its payer.
     */
    public function __construct(
        private RefundOrders $orders,
        private Authorizer $permissions,
        private PayerVisibility $visibility,
    ) {}

    /**
     * The words of an order for the person a reauthentication is for; null to name it by its id.
     *
     * @param  string  $orderId  The id the reauthentication names.
     * @param  Caller  $caller  The person the reauthentication is for.
     */
    public function words(string $orderId, Caller $caller): ?string
    {
        $order = $this->orders->find($orderId);
        $payment = $order === null ? null : Payment::query()->whereKey($order->payment_id)->first();
        $payer = $payment === null ? null : Person::query()->whereKey($payment->payer_person_id)->first();
        if ($order === null || $payer === null || $this->permissions->checkRecord($caller, Permission::MoneyRefundOrderConfirm, $order) !== true || ! $this->visibility->shows($caller, $payer->publicId())) {
            return null;
        }

        return 'A refund of '.LedgerAmounts::words(new Money($order->amount, $order->currency))." to {$payer->display_name}";
    }
}
