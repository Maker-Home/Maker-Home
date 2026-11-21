<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Ledger\CreditHolds;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Purchases\PurchaseState;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Checkouts\Checkouts;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\Purchases\PurchaseCheckouts;
use App\Services\Purchases\PurchaseCreditColumn;
use App\Services\Purchases\PurchaseCreditHolds;
use App\Services\Purchases\PurchaseCredits;
use App\Services\Purchases\PurchasePlacing;
use App\Services\Purchases\Purchases;
use App\Support\ActedBy;
use App\Support\Ledger\NewPayment;
use Illuminate\Support\Facades\DB;

/**
 * Credit a buyer may spend comes off a purchase (docs/design.md PAY-32, PAY-41), the clock stopped. A buyer on
 * record is shown it as `creditApplied`, and `amountDue` is what the checkout is for; the first checkout keeps
 * what comes off as the purchase's hold, once, under the buyer's lock, so a billing run between the checkout
 * and the payment spends none of it, a payout takes only what is not held, and the card pays the rest. A
 * purchase run out, canceled or ended unfulfilled frees its hold. Credit that covers the whole is completed
 * with no checkout and no charge, and its receipt says it was paid with credit. A visitor's purchase takes none. Credit taken back before the payment arrives ends the purchase
 * unfulfilled, its payment refunded at once. A refund of the card's part and a void of the credit's part give
 * each back where it came from. While the column is pending, nothing is held and nothing comes off. Payments,
 * so each protection has its test.
 */
final class PurchaseCreditTest extends PurchasesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_the_credit_comes_off_and_the_first_checkout_holds_it_once(): void
    {
        $buyer = $this->buyerWithCredit(800);
        $started = $this->purchases->made([2000], $buyer);

        $this->read($started)->assertStatus(200)->assertJsonPath('price.total.amount', 2000)->assertJsonPath('creditApplied.amount', 800)->assertJsonPath('amountDue.amount', 1200);
        $this->startCheckout($started, ['expectedTotal' => $this->total(2000)])->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 1200);
        $this->assertSame([0, 0], [$this->stand($started)->credit_applied, $this->stored(Checkout::class)->where('purchase_id', $started->view->purchase->id)->count()], 'A refused start writes nothing.');

        $this->startCheckout($started)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1200);

        $this->assertSame(800, $this->stand($started)->credit_applied);
        $this->assertSame(0, $this->reader()->spendableTotal($buyer), 'What it holds is spent by nothing else.');
        $this->given($buyer, 500);
        $this->read($started)->assertJsonPath('creditApplied.amount', 800)->assertJsonPath('amountDue.amount', 1200);
        $this->startCheckout($started)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1200);
        $this->assertSame([800, 500], [$this->stand($started)->credit_applied, $this->reader()->spendableTotal($buyer)], 'The hold is written once.');
    }

    public function test_a_billing_run_between_the_checkout_and_the_payment_leaves_the_hold_and_the_card_pays_the_rest(): void
    {
        $buyer = $this->buyerWithCredit(800);
        $started = $this->purchases->made([2000], $buyer);
        $begun = $this->startCheckout($started)->assertStatus(201);
        $dues = $this->ledgerRows->invoice($buyer, [3000]);

        $this->assertSame(0, $this->ledger()->spendCredit($dues), 'The run spends none of what the purchase holds.');
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);
        $this->work();

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $invoice = $this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole();
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->pluck('id')->all();
        $this->assertSame(800, (int) $this->stored(PaymentAllocation::class)->whereIn('invoice_line_id', $lines)->whereNotNull('credit_id')->sum('amount'), 'The hold is spent on its invoice.');
        $payment = $this->stored(Payment::class)->where('payer_person_id', $buyer->id)->sole();
        $this->assertSame([1200, 1200], [$payment->amount, (int) $this->stored(PaymentAllocation::class)->where('payment_id', $payment->id)->sum('amount')], 'The card pays the rest.');
        $this->assertSame([0, 3000], [$this->reader()->view($invoice)->owed(), $this->reader()->view($dues)->owed()]);
        $this->assertSame([0, 0], [$this->reader()->spendableTotal($buyer), $this->reader()->balance($buyer)->inCredit->amount]);
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED], $this->noticesQueued($payment->public_id), 'The receipt names what the card paid.');
    }

    public function test_a_payout_takes_only_what_the_purchase_does_not_hold(): void
    {
        $buyer = $this->buyerWithCredit(1100);
        $started = $this->purchases->made([2000], $buyer);
        $this->startCheckout($started)->assertStatus(201);
        $this->given($buyer, 600);
        $admin = ActedBy::person($this->people->person());

        $refused = DB::transaction(fn (): mixed => $this->ledger()->orderPayout($buyer, $this->ledgerRows->money(700), LedgerOutsideMethod::Check, null, $admin));
        $this->assertSame(RefusalCode::NotEnoughCredit, $refused->code ?? null);
        $this->assertSame(0, $this->stored(CreditPayoutOrder::class)->where('payer_person_id', $buyer->id)->count());

        $this->assertInstanceOf(CreditPayoutOrder::class, DB::transaction(fn (): mixed => $this->ledger()->orderPayout($buyer, $this->ledgerRows->money(600), LedgerOutsideMethod::Check, null, $admin)));
    }

    public function test_a_purchase_run_out_frees_what_it_held(): void
    {
        $buyer = $this->buyerWithCredit(800);
        $started = $this->purchases->made([2000], $buyer);
        $this->startCheckout($started)->assertStatus(201);
        $this->assertSame(0, $this->reader()->spendableTotal($buyer));

        $this->travelTo($started->view->purchase->expires_at->addSecond());

        $this->assertSame(PurchaseState::Expired, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertSame(800, $this->reader()->spendableTotal($buyer), 'Freed with no sweep.');
        $dues = $this->ledgerRows->invoice($buyer, [3000]);
        $this->assertSame(800, $this->ledger()->spendCredit($dues));
    }

    public function test_credit_that_covers_the_whole_completes_it_with_no_checkout_or_charge_and_sends_the_credit_receipt(): void
    {
        $buyer = $this->buyerWithCredit(3000);
        $started = $this->purchases->made([2000], $buyer);
        $this->read($started)->assertJsonPath('creditApplied.amount', 2000)->assertJsonPath('amountDue.amount', 0);
        $this->startCheckout($started)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/completion', ['secret' => $started->secret], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'completed')->assertJsonPath('creditApplied.amount', 2000)->assertJsonPath('amountDue.amount', 0);

        $purchase = $this->stand($started);
        $this->assertSame([2000, 1, 1], [$purchase->credit_applied, $this->type->places, $this->type->placedTold]);
        $invoice = $this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole();
        $this->assertSame(0, $this->reader()->view($invoice)->owed(), 'The credit paid it.');
        $this->assertSame(0, $this->stored(Checkout::class)->where('purchase_id', $purchase->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $buyer->id)->count());
        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $buyer->id)->count(), 'No payment.');
        $this->assertSame([LedgerNotices::PAID_WITH_CREDIT], $this->noticesQueued($invoice->public_id), 'The receipt says it was paid with credit.');
        $this->runNotice(LedgerNotices::PAID_WITH_CREDIT, $invoice->public_id);
        $sent = $this->notifier->sent[count($this->notifier->sent) - 1];
        $this->assertSame([LedgerNotices::PAID_WITH_CREDIT, '$20.00'], [$sent['key'], $sent['target']->parameters['amount'] ?? null]);
        $this->assertSame(1000, $this->reader()->spendableTotal($buyer));
    }

    public function test_a_purchase_canceled_frees_what_it_held(): void
    {
        $buyer = $this->buyerWithCredit(800);
        $started = $this->purchases->made([2000], $buyer);
        $this->startCheckout($started)->assertStatus(201);
        $this->assertSame(0, $this->reader()->spendableTotal($buyer));

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancellation', ['secret' => $started->secret])->assertStatus(200);

        $this->assertSame(PurchaseState::Canceled, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertSame(800, $this->reader()->spendableTotal($buyer), 'Freed with nothing written.');
        $this->assertSame(800, $this->ledger()->spendCredit($this->ledgerRows->invoice($buyer, [3000])));
    }

    public function test_a_purchase_ended_unfulfilled_frees_what_it_held_and_spends_none_of_it(): void
    {
        $buyer = $this->buyerWithCredit(800);
        $started = $this->purchases->made([2000], $buyer);
        $this->type->notGiven = 'The seat is no longer there.';

        $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame([PurchaseState::Unfulfilled, null], [$this->app->make(Purchases::class)->stateOf($purchase), $purchase->invoice_id]);
        $this->assertSame(0, (int) $this->stored(PaymentAllocation::class)->whereNotNull('credit_id')->whereIn('credit_id', $this->stored(Credit::class)->where('payer_person_id', $buyer->id)->select('id'))->sum('amount'), 'None of the credit was spent.');
        $this->assertSame(800, $this->reader()->spendableTotal($buyer), 'Freed with nothing written.');
    }

    public function test_a_visitors_purchase_takes_no_credit(): void
    {
        $started = $this->purchases->made([2000], email: 'visitor-'.bin2hex(random_bytes(4)).'@example.org');

        $this->read($started)->assertJsonPath('creditApplied.amount', 0)->assertJsonPath('amountDue.amount', 2000);
        $this->startCheckout($started)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 2000);
        $this->assertSame(0, $this->stand($started)->credit_applied);
    }

    public function test_credit_taken_back_before_the_payment_arrives_ends_it_unfulfilled_and_refunds_the_payment(): void
    {
        $buyer = $this->people->person();
        $earlier = $this->ledgerRows->invoice($buyer, [500]);
        $cash = DB::transaction(fn (): mixed => $this->ledger()->recordPayment(new NewPayment($buyer, $this->ledgerRows->money(1300), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->reader()->linesOf($earlier), recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);
        $started = $this->purchases->made([2000], $buyer);
        $begun = $this->startCheckout($started)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1200);
        $held = $this->stored(Credit::class)->where('from_payment_id', $cash->id)->sole();

        $refund = DB::transaction(fn (): mixed => $this->ledger()->refundAsMade($cash, 'byhand.'.$this->unknownId()->value, 'Handed back at the desk.', 800, by: ActedBy::person($this->people->person()), creditFirst: true));
        $this->assertInstanceOf(Refund::class, $refund);
        $this->assertSame(800, (int) $this->stored(RefundCredit::class)->where('credit_id', $held->id)->sum('amount'), 'The money that went back takes the credit the purchase held.');

        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);
        $this->work();

        $purchase = $this->stand($started);
        $this->assertSame([PurchaseState::Unfulfilled, PurchasePlacing::CREDIT_CHANGED, null], [$this->app->make(Purchases::class)->stateOf($purchase), $purchase->unfulfilled_reason, $purchase->invoice_id]);
        $this->assertSame(0, $this->type->placedTold, 'Nothing of it is given.');
        $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf((string) $begun->json('checkout.id'))->charge_reference)->sole();
        $order = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame(1200, $order->amount, 'The payment goes back at once.');
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id));
    }

    public function test_a_refund_of_the_cards_part_and_a_void_of_the_credits_part_give_each_back_where_it_came_from(): void
    {
        $buyer = $this->buyerWithCredit(800);
        $started = $this->purchases->made([2000], $buyer);
        [$checkoutId] = $this->pay($started);
        $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf($checkoutId)->charge_reference)->sole();
        $invoice = $this->stored(Invoice::class)->whereKey($this->stand($started)->invoice_id)->sole();
        $line = $this->reader()->linesOf($invoice)[0];

        $refund = DB::transaction(fn (): mixed => $this->ledger()->refundAsMade($payment, 'company.'.$this->unknownId()->value, 'Refunded at the company.', 1200, by: ActedBy::system()));
        $this->assertInstanceOf(Refund::class, $refund);
        $this->assertSame(0, $this->reader()->spendableTotal($buyer), 'The card\'s part went back to the card, and no credit is made of it.');

        $voided = DB::transaction(fn (): mixed => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2000, 'The seat is not given.', ActedBy::system()));
        $this->assertInstanceOf(InvoiceAdjustment::class, $voided);

        $back = $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sole();
        $this->assertSame([800, null, $buyer->id], [$back->amount, $back->from_payment_id, $back->payer_person_id], 'The credit\'s part comes back as credit to spend.');
        $this->assertSame(800, $this->reader()->spendableTotal($buyer));
    }

    public function test_while_the_column_is_pending_nothing_is_held_and_nothing_comes_off(): void
    {
        $buyer = $this->buyerWithCredit(800);
        $window = $this->app->make(MigrationWindow::class);
        $window->during(static function (): void {
            DB::statement('ALTER TABLE purchases DROP COLUMN credit_applied');
        });
        try {
            $this->forgetCredits();
            $started = $this->purchases->made([2000], $buyer);

            $this->read($started)->assertStatus(200)->assertJsonPath('creditApplied.amount', 0)->assertJsonPath('amountDue.amount', 2000);
            $this->startCheckout($started)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 2000);
            $this->assertSame(800, $this->reader()->spendableTotal($buyer), 'Nothing is held.');
        } finally {
            // The migration's own statements put the column back for the tests after this one.
            $window->during(static function (): void {
                DB::statement('ALTER TABLE purchases ADD COLUMN credit_applied bigint NOT NULL DEFAULT 0');
                DB::statement('ALTER TABLE purchases ALTER COLUMN credit_applied DROP DEFAULT');
                DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_credit_applied_check CHECK (credit_applied >= 0)');
            });
            $this->forgetCredits();
        }
    }

    /**
     * A buyer on record with credit to spend.
     *
     * @param  int  $amount  How much, in minor units.
     */
    private function buyerWithCredit(int $amount): Person
    {
        $buyer = $this->people->person();
        $this->given($buyer, $amount);

        return $buyer;
    }

    /**
     * Give a person credit to spend.
     *
     * @param  Person  $person  The person.
     * @param  int  $amount  How much, in minor units.
     */
    private function given(Person $person, int $amount): void
    {
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->ledger()->giveCredit($person, $this->ledgerRows->money($amount), 'A sample credit.')));
    }

    /**
     * An amount in the organization's currency, as a call sends it.
     *
     * @param  int  $amount  In minor units.
     * @return array{amount: int, currency: string}
     */
    private function total(int $amount): array
    {
        return ['amount' => $amount, 'currency' => self::CURRENCY];
    }

    /**
     * The ledger's reader.
     */
    private function reader(): LedgerReader
    {
        return $this->app->make(LedgerReader::class);
    }

    /**
     * Forget what holds whether the column is there, so the next call asks afresh.
     */
    private function forgetCredits(): void
    {
        foreach ([PurchaseCreditColumn::class, CreditHolds::class, PurchaseCreditHolds::class, LedgerReader::class, Ledger::class, PurchaseCredits::class, Purchases::class, PurchaseCheckouts::class, Checkouts::class, PurchasePlacing::class] as $holder) {
            $this->app->forgetInstance($holder);
        }
    }
}
