<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Catalogue\Permission;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Purchases\PurchaseState;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Purchases\Purchases;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * A purchase paid for and not given, whose refund made at once the company declined, so its payment is kept
 * as credit awaiting a decision (docs/design.md PAY-2, PAY-24, PAY-41): the treasurer gives the money back to
 * the card it came from, from that credit.
 */
final class UnfulfilledPurchaseRefundTest extends PurchasesTestCase
{
    public function test_an_unfulfilled_purchases_payment_is_given_back_to_its_card(): void
    {
        $started = $this->purchases->made([1800]);
        $this->type->throws = true;
        [$id] = $this->pay($started, refunds: 'neverWorks');
        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Unfulfilled, $this->app->make(Purchases::class)->stateOf($purchase));
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        // The company declined the refund made at once; the treasurer's is given.
        $this->company->refundsEnd[$charge->public_id] = 'succeeded';
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertSame(1800, $this->app->make(LedgerReader::class)->balance($buyer)->awaitingDecision->amount);
        [$admin] = $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $orders = $this->app->make(RefundOrders::class);

        $order = $orders->order($payment, new Money(1800, self::CURRENCY), null, 'The class could not be given.', ActedBy::person($admin));
        $this->assertNotInstanceOf(Refusal::class, $order);
        $this->assertNotInstanceOf(Refusal::class, $orders->confirm($order, ActedBy::person($admin)));
        $this->work();

        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame(1800, (int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'));
        $this->assertSame(PaymentReportsRefundState::Succeeded, $orders->stateOf($orders->find($order->public_id) ?? $order));
        $balance = $this->app->make(LedgerReader::class)->balance($buyer);
        $this->assertSame([0, 0], [$balance->awaitingDecision->amount, $balance->inCredit->amount]);
    }
}
