<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Payment;
use App\Services\Ledger\PaymentsAwaitingDecision;

/**
 * A payment that could not be applied says what it was for (docs/design.md PAY-2, PAY-41, QUE-2): it is in
 * the treasurer's queue from the transaction that recorded it, and its read names the purchase it paid,
 * by its type, what it buys from, where it stands and why it was not given. A payment of no purchase names
 * none.
 */
final class PaymentPurchaseTest extends PurchasesTestCase
{
    public function test_a_payment_whose_purchase_could_not_be_given_is_in_the_queue_and_its_read_names_the_purchase_and_the_reason(): void
    {
        $started = $this->purchases->made([1800]);
        $this->type->throws = true;

        [$id] = $this->pay($started, refunds: 'neverWorks');

        $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertNotNull($this->app->make(PaymentsAwaitingDecision::class)->find($payment->publicId()), 'The refund made at once was declined, so the treasurer\'s queue holds it.');
        [, $as] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $purchase = $this->stand($started);

        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, null, $as)->assertStatus(200)
            ->assertJsonPath('awaitingDecision', true)
            ->assertJsonPath('purchase.id', $purchase->public_id)
            ->assertJsonPath('purchase.type', 'eventRegistration')
            ->assertJsonPath('purchase.subject.id', $purchase->subject_reference)
            ->assertJsonPath('purchase.subject.name', 'A sample class')
            ->assertJsonPath('purchase.state', 'unfulfilled')
            ->assertJsonPath('purchase.unfulfilledReason', 'What was bought could not be created.')
            ->assertHeader('Cache-Control', 'no-store');
    }

    public function test_a_payment_of_no_purchase_names_none(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [900]);
        $this->ledgerRows->pay($invoice, 900);
        $payment = $this->stored(Payment::class)->where('payer_person_id', $payer->id)->sole();
        [, $as] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, null, $as)->assertStatus(200)->assertJsonPath('purchase', null);
    }
}
