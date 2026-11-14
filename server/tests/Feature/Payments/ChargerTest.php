<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Payments\Charger;
use App\Support\Ledger\PaidLine;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The charger and its worker (docs/design.md PAY-16, MIG-14, section 8.2): an order is a charge row and a
 * job, made in the caller's transaction and gone with it; the job run twice charges once; a line billed
 * elsewhere is refused; an order made with the payer there is dropped unsent past its life and a
 * renewal's never is; a pending charge is settled by reading it; a charge whose answer was lost stays in
 * sending and the settling job records the one charge; an answer after the guard's limit is recorded as
 * it came; a refusal says nothing was done; a handler that throws leaves the payment as credit awaiting a
 * decision; a failed charge is announced and its origin told. Time is moved with the clock.
 */
final class ChargerTest extends PaymentsTestCase
{
    public function test_a_charge_s_job_run_twice_charges_once_and_pays_its_lines(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $invoice = $this->ledgerRows->invoice($payer, [1500, 1000]);
        $charge = $this->payments->charge($invoice);

        $this->assertSame(PaymentsChargeState::Ordered, $charge->state);
        $this->assertSame(1, $this->waiting(), 'The order pushed its job in its own transaction.');
        DB::table('jobs')->insert(DB::table('jobs')->where('queue', $this->queue)->get(['queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at'])->map(static fn (object $row): array => (array) $row)->all());
        $this->assertSame(2, $this->work());

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $stored->state);
        $this->assertSame([$charge->public_id => 1], $this->company->taken, 'The company took the money once.');
        $this->assertSame(2500, $stored->amount);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count(), 'One payment, under the charge\'s own id.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertNotNull($stored->provider_reference);
        $this->assertSame(1, $this->hooksAbout('payment.succeeded', 'paymentId', $this->stored(Payment::class)->where('reference', $charge->public_id)->sole()->public_id));
    }

    public function test_an_order_rolled_back_leaves_no_charge_no_job_and_no_hook(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $invoice = $this->ledgerRows->invoice($payer, [900]);
        $hooks = DB::table('hook_outbox')->count();

        try {
            DB::transaction(function () use ($invoice): void {
                $this->payments->charge($invoice);

                throw new \RuntimeException('What the charge was for failed after it was ordered.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting());
        $this->assertSame($hooks, DB::table('hook_outbox')->count());
        $this->assertSame([], $this->company->taken);
    }

    public function test_the_same_order_made_twice_is_one_charge_and_an_open_charge_answers_another_order_of_its_lines(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $invoice = $this->ledgerRows->invoice($payer, [700]);
        $key = 'renewal:'.$this->unknownId()->value;

        $first = $this->payments->charge($invoice, originKey: $key);
        $again = $this->payments->charge($invoice, originKey: $key);
        $other = $this->payments->charge($invoice);

        $this->assertSame([$first->id, $first->id], [$again->id, $other->id]);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(1, $this->waiting());
        $this->work();
        $this->assertSame([$first->public_id => 1], $this->company->taken);
        $stranger = $this->people->person();
        $this->savedFake($stranger, $provider);
        $this->expectException(\LogicException::class);
        $this->payments->charge($this->ledgerRows->invoice($stranger, [100]), originKey: $key);
    }

    public function test_a_line_for_a_membership_billed_elsewhere_is_refused_and_an_order_outside_a_transaction_throws(): void
    {
        $provider = $this->fakeProvider();
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $this->savedFake($payer, $provider);
        $invoice = $this->ledgerRows->invoice($payer, [4000], InvoiceLineKind::MembershipTerm, forId: $membership->public_id);
        DB::transaction(fn (): bool => $this->app->make(Memberships::class)->changeBiller($membership, MembershipBiller::ImportSource));
        $lines = $this->app->make(LedgerReader::class)->linesOf($invoice);
        $order = new ChargeOrder($payer, $lines, PaymentsChargeOrigin::Renewal, 'Dues', false);

        $refused = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedMethod($order));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InChargeElsewhere, $refused->code);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->expectException(\LogicException::class);
        $this->app->make(Charger::class)->chargeSavedMethod($order);
    }

    public function test_an_order_made_with_the_payer_there_is_dropped_unsent_past_its_life_and_a_renewal_s_never_is(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $present = $this->payments->charge($this->ledgerRows->invoice($payer, [500]), payerPresent: true);
        $renewal = $this->payments->charge($this->ledgerRows->invoice($payer, [600]));
        $told = [];
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Renewal, static function (Charge $charge) use (&$told): void {
            $told[] = [$charge->public_id, $charge->state];
        });
        DB::table('jobs')->where('queue', $this->queue)->delete();

        $this->travel(PaymentsSettings::DEFAULT_PAYER_PRESENT_LIFE_SECONDS + 60)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Dropped, $this->stored(Charge::class)->whereKey($present->id)->sole()->state);
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($renewal->id)->sole()->state);
        $this->assertSame([$renewal->public_id => 1], $this->company->taken, 'The dropped order was never sent.');
        $this->assertContains([$present->public_id, PaymentsChargeState::Dropped], $told);
    }

    public function test_a_pending_charge_is_settled_by_reading_it_at_its_provider(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider, 'pending');
        $invoice = $this->ledgerRows->invoice($payer, [1200]);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());

        $held = $this->company->charges[$charge->public_id];
        $this->company->charges[$charge->public_id] = new PaymentCharge($held->reference, 'fake-ch-'.$held->reference, PaymentOutcome::Succeeded, null, $held->amount, $held->at);
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame([$charge->public_id => 1], $this->company->taken);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_charge_whose_answer_was_lost_stays_in_sending_and_the_settling_job_records_the_one_charge(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $invoice = $this->ledgerRows->invoice($payer, [3000]);
        $charge = $this->payments->charge($invoice);
        $this->company->actsWithoutAnswering = ['chargeSavedMethod'];

        $this->work();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state, 'An outcome not known is never a failure.');
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());

        $this->settle();
        $this->assertSame(0, $this->waiting(), 'A charge sent within the setting is left to its worker.');
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame([$charge->public_id => 1], $this->company->taken, 'Settled by reading it, never charged again.');
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
    }

    public function test_a_charge_sent_that_its_provider_never_had_is_sent_again_under_the_same_key(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [800]));
        $this->script->misbehave($provider->name(), 'chargeSavedMethod', 'throw');

        $this->work();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame([], $this->company->taken);

        $this->script->misbehave($provider->name(), 'chargeSavedMethod', 'none');
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame([$charge->public_id => 1], $this->company->taken);
    }

    public function test_an_answer_after_the_guard_s_limit_is_recorded_as_it_came_and_charges_once(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1100]));
        $this->script->misbehave($provider->name(), 'chargeSavedMethod', 'slow');

        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $stored->state, 'A late answer is an answer.');
        $this->assertSame([$charge->public_id => 1], $this->company->taken);
        $this->assertGreaterThan(0, DB::table('provider_faults')->where('provider_id', $provider->recordId)->count(), 'Its lateness is recorded against the provider.');
        $this->settle();
        $this->work();
        $this->assertSame([$charge->public_id => 1], $this->company->taken);
    }

    public function test_a_charge_that_fails_is_announced_and_told_to_its_origin_and_pays_nothing(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider, PaymentFailureReason::TryAgainLater->value);
        $invoice = $this->ledgerRows->invoice($payer, [2000]);
        $told = [];
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Renewal, static function (Charge $charge) use (&$told): void {
            $told[] = [$charge->state, $charge->failure_reason];
        });
        $charge = $this->payments->charge($invoice);

        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame(PaymentsChargeState::Failed, $stored->state);
        $this->assertSame(PaymentFailureReason::TryAgainLater, $stored->failure_reason);
        $this->assertSame([[PaymentsChargeState::Failed, PaymentFailureReason::TryAgainLater]], $told);
        $this->assertSame(1, $this->hooksAbout('payment.failed', 'chargeId', $charge->public_id));
        $this->assertSame(2000, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_refusal_of_a_provider_that_cannot_take_it_now_orders_it_again_and_it_goes_through_later(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [400]));
        $this->company->answersWrong['chargeSavedMethod'] = 'emptyRefusal';

        $this->work();
        $this->assertSame(PaymentsChargeState::Ordered, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state, 'A refusal says nothing was done.');

        unset($this->company->answersWrong['chargeSavedMethod']);
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_a_handler_that_throws_leaves_the_payment_recorded_as_credit_awaiting_a_decision(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineKind::ServiceTerm, static fn (): PaidLineHandler => new class implements PaidLineHandler
        {
            /**
             * Throw, as a handler with a defect would.
             *
             * @param  PaidLine  $paid  The line.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function paid(PaidLine $paid): void
            {
                throw new \RuntimeException('The handler failed.');
            }
        });
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1800], InvoiceLineKind::ServiceTerm));

        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $credit = $this->stored(Credit::class)->where('from_payment_id', $payment->id)->sole();
        $this->assertTrue($credit->awaiting_decision);
        $this->assertSame(1800, $credit->amount);
    }

    public function test_a_charge_whose_line_was_paid_meanwhile_is_recorded_awaiting_a_decision(): void
    {
        $provider = $this->fakeProvider();
        $payer = $this->people->person();
        $this->savedFake($payer, $provider);
        $invoice = $this->ledgerRows->invoice($payer, [1300]);
        $charge = $this->payments->charge($invoice);
        $this->ledgerRows->pay($invoice);

        $this->work();

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertTrue($this->stored(Credit::class)->where('from_payment_id', $payment->id)->sole()->awaiting_decision);
        $this->assertSame([1300, self::CURRENCY], [$payment->amount, $payment->currency]);
    }
}
