<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Purchases\PurchaseMadeType;
use App\Enums\Purchases\PurchaseState;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Services\Purchases\Purchases;

/**
 * Paying a purchase before any invoice exists (docs/design.md PAY-2): its checkout, its charge with no
 * payer, and its placing in the charge's own transaction.
 */
final class PurchasePaymentTest extends PurchasesTestCase
{
    public function test_a_purchase_paid_makes_one_person_one_invoice_of_the_charges_amount_and_one_payment(): void
    {
        $started = $this->purchases->made([1500, 700]);
        $peopleBefore = $this->stored(Person::class)->count();

        $begun = $this->startCheckout($started)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('checkout.purpose', 'purchase')->assertJsonPath('checkout.amount.amount', 2200)
            ->assertJsonPath('checkout.purchaseId', $started->view->purchase->public_id);
        $id = (string) $begun->json('checkout.id');
        $secret = (string) $begun->json('secret');
        $this->complete($id, $secret)->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->complete($id, $secret)->assertStatus(202);
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertNull($charge->person_id, 'The charge names no payer while the buyer is not on record.');
        $this->assertSame($peopleBefore, $this->stored(Person::class)->count(), 'Nobody is made before the charge succeeds.');

        $this->work();
        $this->work();

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame($peopleBefore + 1, $this->stored(Person::class)->count(), 'One person is made.');
        $this->assertNotNull($purchase->buyer_person_id);
        $invoice = $this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole();
        $this->assertSame($purchase->buyer_person_id, $invoice->payer_person_id);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $charge = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $charge->state);
        $this->assertSame($purchase->buyer_person_id, $charge->person_id);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame(1, $this->type->places, 'The type placed it once.');
        $this->assertSame(1, $this->type->placedTold, 'The type was told once.');
        $this->assertNull($this->app->make(PurchaseDetailsStore::class)->of($purchase), 'What was typed is deleted.');

        $this->read($started)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('state', 'completed')
            ->assertJsonPath('made.0.type', PurchaseMadeType::Invoice->value)->assertJsonPath('made.0.id', $invoice->public_id)
            ->assertJsonPath('price.total.amount', 2200)->assertJsonPath('checkoutId', $id);
        $this->complete($id, $secret)->assertStatus(202)->assertJsonPath('state', 'succeeded');
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count(), 'Paid again, it is still one payment.');
        $this->assertSame(1, $this->stored(Checkout::class)->where('purchase_id', $purchase->id)->count());
    }

    public function test_a_declined_card_makes_nobody_and_the_same_checkout_tried_again_pays_it(): void
    {
        $started = $this->purchases->made([1200]);
        $peopleBefore = $this->stored(Person::class)->count();

        [$id, $secret] = $this->pay($started, 'declined');

        $this->assertSame($peopleBefore, $this->stored(Person::class)->count(), 'A decline makes no person.');
        $purchase = $this->stand($started);
        $this->assertNull($purchase->invoice_id, 'A decline makes no invoice.');
        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertNotNull($this->app->make(PurchaseDetailsStore::class)->of($purchase), 'What was typed waits for a second try.');

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retries', ['secret' => $secret])->assertStatus(200)->assertJsonPath('state', 'open');
        $this->complete($id, $secret)->assertStatus(202);
        $this->work();

        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertSame($peopleBefore + 1, $this->stored(Person::class)->count());
    }
}
