<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Purchases\PurchaseState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\ContactPoint;
use App\Models\Purchases\PurchaseMade;
use App\Services\Ledger\LedgerNotices;
use App\Services\PaymentReports\AutomaticRefunds;
use App\Services\Purchases\PurchasePlacing;
use App\Services\Purchases\Purchases;
use App\Support\Payments\PaymentsSettings;
use App\Support\Purchases\StartedPurchase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A purchase that cannot be given is never placed, and its payment goes back at once (docs/design.md PAY-24,
 * PAY-16): a charge settled as not taken and later settled by hand as taken, whose purchase was canceled or
 * ran out meanwhile, ends unfulfilled, its time to pay run out; one still open while its charge is out is
 * placed. A handler of a purchase's paid line that throws is a placing that failed: tried again, and after
 * the last try the purchase ends unfulfilled with nothing of it made, so it is never both given and
 * refunded. The clock is stopped, and the company is the fake, scripted through the plugin's contract.
 */
final class PurchaseNotPlacedTest extends PurchasesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_canceled_purchase_whose_failed_charge_is_settled_as_taken_is_not_placed_and_is_refunded_at_once(): void
    {
        $started = $this->purchases->made([1800], $this->people->person());
        $charge = $this->failedCharge($started);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancel', ['secret' => $started->secret])->assertStatus(200)->assertJsonPath('state', 'canceled');

        $this->contradictedAndTaken($charge)->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $this->assertLatePaymentGoesBack($started, $charge);
    }

    public function test_a_visitors_canceled_purchase_paid_late_is_refunded_and_the_visitor_told_once_at_the_address_typed(): void
    {
        $email = 'late-'.bin2hex(random_bytes(5)).'@example.org';
        $started = $this->purchases->made([1800], email: $email);
        $charge = $this->failedCharge($started);
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancel', ['secret' => $started->secret])->assertStatus(200)->assertJsonPath('state', 'canceled');

        $this->contradictedAndTaken($charge)->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $this->assertLatePaymentGoesBack($started, $charge);
        $buyer = $this->stand($started)->buyer_person_id;
        $this->assertNotNull($buyer);
        $this->assertSame(1, $this->stored(ContactPoint::class)->where('person_id', $buyer)->whereRaw('lower(value) = lower(?)', [$email])->count(), 'The buyer is put on record with the address typed, where the message goes.');
    }

    public function test_a_second_report_and_a_second_hand_settlement_of_a_late_payment_refund_it_once(): void
    {
        $started = $this->purchases->made([1800]);
        $charge = $this->failedCharge($started);
        $this->travelTo($started->view->purchase->expires_at->addSecond());
        $this->contradictedAndTaken($charge)->assertStatus(200);

        // The second report agrees with how it is settled now, so nothing contradicts it.
        $this->contradictedAndTaken($charge)->assertJsonPath('error.code', 'chargeNotStuck');
        $this->assertNull($this->stored(Charge::class)->whereKey($charge->id)->sole()->reported_outcome);

        $this->assertLatePaymentGoesBack($started, $charge);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
    }

    public function test_a_handler_that_throws_twice_on_a_purchases_line_is_placed_once_on_the_third_try(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::Fee);
        $handler->throwsTimes = 2;
        $started = $this->purchases->made([1800]);

        [$id] = $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame([PurchasePlacing::TRIES, 1], [$this->type->tries, $this->type->placedTold]);
        $this->assertCount(1, $handler->lines());
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $purchase->buyer_person_id)->count(), 'Placed once.');
        $this->assertSame(1, $this->stored(PurchaseMade::class)->where('purchase_id', $purchase->id)->distinct()->count('made_reference'));
        $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count(), 'Nothing goes back.');
    }

    public function test_an_expired_purchase_whose_failed_charge_is_settled_as_taken_is_not_placed_and_is_refunded_at_once(): void
    {
        $started = $this->purchases->made([1800]);
        $charge = $this->failedCharge($started);
        $this->travelTo($started->view->purchase->expires_at->addSecond());
        $this->assertSame(PurchaseState::Expired, $this->app->make(Purchases::class)->stateOf($this->stand($started)));

        $this->contradictedAndTaken($charge)->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $this->assertLatePaymentGoesBack($started, $charge);
    }

    public function test_a_purchase_whose_charge_is_pending_past_its_time_and_then_succeeds_is_placed(): void
    {
        $started = $this->purchases->made([1800]);
        [$id] = $this->pay($started, 'pending');
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $this->assertLessThan(now(), $started->view->purchase->expires_at, 'Its time has passed.');
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;

        $this->callOperationFromRead('POST', '/api/v1/charges/'.$charge->public_id.'/settle', ['outcome' => 'taken', 'companyReference' => $this->takenAtCompany($charge), 'takenOn' => $this->ledgerRows->day(0)], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertSame([1, 1], [$this->type->places, $this->type->placedTold]);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count(), 'Nothing goes back.');
    }

    public function test_a_handler_that_throws_once_on_a_purchases_line_is_tried_again_and_placed(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::Fee);
        $handler->throwsTimes = 1;
        $started = $this->purchases->made([1800]);

        [$id] = $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame([2, 1], [$this->type->tries, $this->type->placedTold], 'Placed again on the second try, and its type told once.');
        $this->assertCount(1, $handler->lines());
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $purchase->buyer_person_id)->count(), 'One invoice.');
        $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame(0, $this->stored(Credit::class)->where('from_payment_id', $payment->id)->count(), 'The payment paid the invoice.');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count());
    }

    public function test_a_handler_that_throws_on_every_try_leaves_the_purchase_unfulfilled_with_nothing_made_and_refunded_at_once(): void
    {
        $log = $this->recordedLog();
        $this->handlerOf(InvoiceLineType::Fee)->throws = true;
        $started = $this->purchases->made([1800]);

        [$id] = $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Unfulfilled, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame(PurchasePlacing::NOT_CREATED, $purchase->unfulfilled_reason);
        $this->assertNull($purchase->completed_at, 'It never reads completed.');
        $this->assertNull($purchase->invoice_id);
        $this->assertSame(0, $this->stored(PurchaseMade::class)->where('purchase_id', $purchase->id)->count(), 'Nothing of it is made.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $purchase->buyer_person_id)->count(), 'Nothing is owed.');
        $this->assertSame([PurchasePlacing::TRIES, 0], [$this->type->tries, $this->type->placedTold], 'Each try placed it and was rolled back; its type is never told.');
        $this->assertCount(PurchasePlacing::TRIES, array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && $entry['message'] === 'A handler of a purchase\'s paid line threw, and the charge is recorded again'));
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $charge->state);
        $this->assertRefundedOnceAndTold($charge, PurchasePlacing::NOT_CREATED);
    }

    public function test_a_stuck_charge_settled_by_hand_whose_handler_throws_leaves_the_purchase_unfulfilled_and_refunded(): void
    {
        $started = $this->purchases->made([1800]);
        [$id] = $this->pay($started, 'pending');
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $this->handlerOf(InvoiceLineType::Fee)->throws = true;
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;

        $this->callOperationFromRead('POST', '/api/v1/charges/'.$charge->public_id.'/settle', ['outcome' => 'taken', 'companyReference' => $this->takenAtCompany($charge), 'takenOn' => $this->ledgerRows->day(0)], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $purchase = $this->stand($started);
        $this->assertSame([PurchasePlacing::NOT_CREATED, null, 0], [$purchase->unfulfilled_reason, $purchase->completed_at, $this->type->placedTold]);
        $this->assertSame(0, $this->stored(PurchaseMade::class)->where('purchase_id', $purchase->id)->count());
        $this->assertRefundedOnceAndTold($charge, PurchasePlacing::NOT_CREATED);
    }

    /**
     * What a late payment of a purchase canceled or run out leaves: nothing placed and nothing owed, the
     * purchase unfulfilled with its time run out, one refund made at once that succeeded, and the buyer told
     * once with that reason.
     *
     * @param  StartedPurchase  $started  The purchase.
     * @param  Charge  $charge  Its charge.
     */
    private function assertLatePaymentGoesBack(StartedPurchase $started, Charge $charge): void
    {
        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Unfulfilled, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame(PurchasePlacing::TIME_RAN_OUT, $purchase->unfulfilled_reason);
        $this->assertSame([0, 0, 0], [$this->type->tries, $this->type->places, $this->type->placedTold], 'Its type is never asked to place it, so no seat is taken.');
        $this->assertNull($purchase->invoice_id);
        $this->assertSame(0, $this->stored(PurchaseMade::class)->where('purchase_id', $purchase->id)->count());
        $this->assertRefundedOnceAndTold($charge, PurchasePlacing::TIME_RAN_OUT);
        $this->read($started)->assertStatus(200)->assertJsonPath('state', 'unfulfilled')->assertJsonPath('unfulfilledReason', PurchasePlacing::TIME_RAN_OUT)
            ->assertJsonPath('refund.state', 'refunded')->assertJsonPath('refund.amount.amount', 1800);
    }

    /**
     * Assert that a charge's payment was kept whole with the reason, refunded once at once with success, and
     * its payer told once by the one message.
     *
     * @param  Charge  $charge  The charge.
     * @param  string  $reason  The reason the payer is told.
     */
    private function assertRefundedOnceAndTold(Charge $charge, string $reason): void
    {
        $this->work();
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $credit = $this->stored(Credit::class)->where('from_payment_id', $payment->id)->where('awaiting_decision', true)->sole();
        $this->assertSame([1800, $reason], [$credit->amount, $credit->reason], 'The payment is kept whole, with the reason.');
        $order = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
        $this->assertTrue(AutomaticRefunds::isAtOnce($order), 'One refund is ordered at once.');
        $this->assertSame([PaymentReportsRefundState::Succeeded, 1800], [$order->state, $order->amount]);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'The buyer is told once, and sent no receipt.');
    }

    /**
     * Pay a purchase with a charge its company declines.
     *
     * @param  StartedPurchase  $started  The purchase.
     */
    private function failedCharge(StartedPurchase $started): Charge
    {
        [$id] = $this->pay($started, 'neverWorks');
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame(PaymentsChargeState::Failed, $charge->state);

        return $charge;
    }

    /**
     * Have the company report a failed charge as taken, and an admin settle it by hand as taken.
     *
     * @param  Charge  $charge  The charge, failed.
     * @return TestResponse<Response>
     */
    private function contradictedAndTaken(Charge $charge): TestResponse
    {
        $companyReference = $this->takenAtCompany($charge);
        DB::transaction(function () use ($charge, $companyReference): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Charge, $companyReference, now()->subMinute()->toDateTimeImmutable(), $charge->public_id, null, PaymentOutcome::Succeeded, null));
        });
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;

        return $this->callOperationFromRead('POST', '/api/v1/charges/'.$charge->public_id.'/settle', ['outcome' => 'taken', 'companyReference' => $companyReference, 'takenOn' => $this->ledgerRows->day(0)], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value]);
    }

    /**
     * Have the company hold a charge as taken, as its own records show it after all: a pending one settled,
     * and a failed one taken. Answers the company's own id for it.
     *
     * @param  Charge  $charge  The charge.
     */
    private function takenAtCompany(Charge $charge): string
    {
        $held = $this->company->charges[$charge->public_id];
        if ($held->outcome === PaymentOutcome::Pending) {
            $this->company->settle($charge->public_id, now()->toDateTimeImmutable());
        } else {
            $this->company->charges[$charge->public_id] = new PaymentCharge($charge->public_id, 'fake-ch-'.$charge->public_id, PaymentOutcome::Succeeded, null, $held->amount, now()->toDateTimeImmutable());
        }

        return (string) $this->company->charges[$charge->public_id]->companyReference;
    }
}
