<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Enums\Payments\PaymentsRemovalState;
use App\Jobs\Payments\CarryOutCharge;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\Payments\MethodRemoval;
use App\Models\People\Person;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\PaymentMethods;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Payments\ToldFollowUps;

/**
 * The worker after the review of the charger's money (docs/design.md PAY-16, PAY-9, MIG-14, MIG-23,
 * MEM-14; decisions 11 and 19 of the plan): a read that fails leaves a sent or pending charge as it was;
 * an order is read again before it is sent and dropped unsent where its method has ended, a line owes less
 * or a line is billed elsewhere; an invoice an import brought is never charged while its source bills it; an order the company keeps
 * not taking is tried soon a few times and fails past its time, at error; a charge the company never had
 * is dropped past its life; a follow-up that throws keeps a payment; a charge of a person merged away is
 * paid for the person kept, on the day its company took it; a second job straight after a lost answer
 * sends nothing; the settling job reaches every charge and reports a stuck one; a description a plugin
 * would refuse is refused at the order; a removal refused for good is reported; a renewal and a recovery
 * case's retry are sent as recurring, and no other origin is. Each money case moves
 * money once, and time is moved with the clock.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ChargeWorkerTest extends PaymentsTestCase
{
    #[Group('slow')]
    public function test_a_read_that_answers_unavailable_leaves_a_sent_charge_sending_and_it_is_recorded_once_the_read_works(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [2500]), payerPresent: true);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->assertSame([$charge->public_id => 1], $this->provider->taken, 'Taken at the company, and the answer lost.');

        $this->provider->answersWrong['getCharge'] = 'unavailable';
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state, 'A read that fails is never the charge\'s own refusal.');

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state, 'Past the payer\'s life, a charge that may have been taken is not dropped.');
        $this->assertSame(0, $this->hooksAbout('payment.failed', 'chargeId', $charge->public_id));

        unset($this->provider->answersWrong['getCharge']);
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame([$charge->public_id => 1], $this->provider->taken, 'The money moved once.');
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
    }

    public function test_a_read_that_throws_leaves_a_sent_charge_sending_and_a_pending_one_pending(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $sent = $this->payments->charge($this->ledgerRows->invoice($payer, [1100]));
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $other = $this->people->person();
        $this->savedFake($other, $plugin, 'pending');
        $pending = $this->payments->charge($this->ledgerRows->invoice($other, [900]));
        $this->work();
        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($pending->id)->sole()->state);

        $this->script->misbehave($plugin->name(), 'getCharge', 'throw');
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($sent->id)->sole()->state);
        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($pending->id)->sole()->state);
        $this->assertSame(0, $this->hooksAbout('payment.failed', 'chargeId', $sent->public_id) + $this->hooksAbout('payment.failed', 'chargeId', $pending->public_id));
        $this->assertSame(1, $this->provider->taken[$sent->public_id]);
    }

    public function test_an_order_made_before_its_method_was_removed_is_never_charged_after_it(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $method = $this->savedFake($payer, $plugin);
        $told = $this->followUpsOf(PaymentsChargeOrigin::Renewal);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [3000]));

        $this->app->make(PaymentMethods::class)->remove($method);
        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::MethodEnded->value], [$stored->state, $stored->detail]);
        $this->assertSame([], $this->provider->taken, 'Nothing was taken from the removed card.');
        $this->assertSame([PaymentsChargeState::Dropped], $told->calls[$charge->public_id]);
        $this->assertSame(PaymentsRemovalState::Done, $this->stored(MethodRemoval::class)->where('payment_method_id', $method->id)->sole()->state);
    }

    public function test_an_order_whose_line_was_paid_at_the_desk_before_it_was_sent_is_dropped_unsent(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1300]);
        $this->provider->answersWrong['chargePaymentMethod'] = 'emptyRefusal';
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertSame(PaymentsChargeState::Ordered, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        $this->travel(10)->hours();
        $this->ledgerRows->pay($invoice);
        unset($this->provider->answersWrong['chargePaymentMethod']);
        $this->travel(5)->minutes();
        $this->settle();
        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::OwesLess->value], [$stored->state, $stored->detail]);
        $this->assertSame([], $this->provider->taken, 'The payer paid once.');
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
    }

    public function test_a_charge_whose_line_was_paid_while_its_call_was_out_is_recorded_awaiting_a_decision(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1300]);
        $charge = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->ledgerRows->pay($invoice);

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertTrue($this->stored(Credit::class)->where('from_payment_id', $payment->id)->sole()->awaiting_decision);
        $this->assertSame([1300, self::CURRENCY], [$payment->amount, $payment->currency]);
        $this->assertSame([$charge->public_id => 1], $this->provider->taken);
    }

    public function test_an_order_whose_membership_went_to_the_other_biller_before_it_was_sent_is_dropped_unsent(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [4000], InvoiceLineType::MembershipTerm, forId: $membership->public_id));

        DB::transaction(fn (): bool => $this->app->make(MembershipRepository::class)->changeBiller($membership, MembershipBiller::ImportSource));
        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::BilledElsewhere->value], [$stored->state, $stored->detail]);
        $this->assertSame([], $this->provider->taken);
    }

    public function test_an_invoice_an_import_brought_is_never_charged_while_its_source_bills_it(): void
    {
        $plugin = $this->fakePlugin();
        $source = $this->importSource();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $key = MoneyImport::invoiceKey($source->id->value, 'inv-'.$this->unknownId()->value);
        $line = new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $payer->public_id, 'A term', $this->ledgerRows->money(3000)));
        $invoice = $this->actors->actingAs(self::importActor(), fn (): Invoice|Refusal => $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::Renewal, [$line], $this->ledgerRows->day(0), originKey: $key)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertTrue($this->app->make(LedgerReader::class)->billedAtSource($invoice), 'The charger asks the ledger\'s one answer.');
        $jobs = $this->waiting();

        $refused = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedPaymentMethod(new ChargeOrder($payer, $this->app->make(LedgerReader::class)->linesOf($invoice), PaymentsChargeOrigin::InvoicePayment, 'Invoice', true)));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InChargeElsewhere, $refused->code);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame($jobs, $this->waiting());
    }

    public function test_an_order_for_a_payer_merged_away_is_refused_and_leaves_no_charge(): void
    {
        $plugin = $this->fakePlugin();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->savedFake($merged, $plugin);
        $invoice = $this->ledgerRows->invoice($merged, [700]);
        $lines = $this->app->make(LedgerReader::class)->linesOf($invoice);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged)));
        $jobs = $this->waiting();

        $refused = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedPaymentMethod(new ChargeOrder($merged, $lines, PaymentsChargeOrigin::InvoicePayment, 'Invoice', true)));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NotFound, $refused->code);
        $this->assertSame(0, $this->stored(Charge::class)->whereIn('person_id', [$kept->id, $merged->id])->count());
        $this->assertSame($jobs, $this->waiting());
    }

    public function test_a_charge_of_a_person_merged_away_while_it_was_out_is_paid_for_the_person_kept(): void
    {
        $plugin = $this->fakePlugin();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->savedFake($merged, $plugin);
        $invoice = $this->ledgerRows->invoice($merged, [1900]);
        $charge = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged)));

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Succeeded, $kept->id], [$stored->state, $stored->person_id]);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertSame($kept->id, $payment->payer_person_id);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame([$charge->public_id => 1], $this->provider->taken);
    }

    public function test_an_order_the_company_cannot_take_now_is_tried_soon_and_a_payer_present_one_fails_after_a_few_tries(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [500]);
        $present = $this->payments->charge($invoice, payerPresent: true);
        $this->provider->answersWrong['chargePaymentMethod'] = 'emptyRefusal';

        $this->work();
        $this->assertSame(1, $this->waiting(), 'Put back, it is pushed again to run a little later.');
        $this->assertSame(PaymentsChargeState::Ordered, $this->stored(Charge::class)->whereKey($present->id)->sole()->state);
        foreach ([1, 2, 4] as $times) {
            $this->assertSame(0, $this->work(), 'Not before its wait.');
            $this->travel(ChargeWorker::QUICK_TRY_SECONDS * $times)->seconds();
            $this->assertSame(1, $this->work());
        }

        $stored = $this->stored(Charge::class)->whereKey($present->id)->sole();
        $this->assertSame([PaymentsChargeState::Failed, PaymentFailureReason::TryAgainLater], [$stored->state, $stored->failure_reason]);
        $this->assertSame(1, $this->hooksAbout('payment.failed', 'chargeId', $present->public_id));
        $this->assertSame(0, $this->waiting());
        unset($this->provider->answersWrong['chargePaymentMethod']);
        $again = $this->payments->charge($invoice, payerPresent: true);
        $this->assertNotSame($present->id, $again->id, 'Its lines are free to be paid at once.');
    }

    public function test_a_renewal_the_company_keeps_not_taking_fails_past_the_setting_s_age_and_is_logged_at_error(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $told = $this->followUpsOf(PaymentsChargeOrigin::Renewal);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [2200]));
        $this->provider->answersWrong['chargePaymentMethod'] = 'emptyRefusal';
        $log = $this->recordedLog();

        $this->work();
        $this->assertFalse($log->has('error', 'A charge its payment company keeps not taking is ordered again'), 'A first put-back is a warning.');
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Ordered, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state, 'A renewal is not failed for a short outage.');
        $this->assertTrue($log->has('error', 'A charge its payment company keeps not taking is ordered again'));

        $this->travel(PaymentsSettings::DEFAULT_ORDERED_GIVE_UP_AFTER_SECONDS)->seconds();
        $this->settle();
        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Failed, PaymentFailureReason::TryAgainLater], [$stored->state, $stored->failure_reason]);
        $this->assertSame(1, $this->hooksAbout('payment.failed', 'chargeId', $charge->public_id));
        $this->assertSame([PaymentsChargeState::Failed], $told->calls[$charge->public_id]);
        $this->assertSame([], $this->provider->taken);
    }

    public function test_a_payer_present_charge_its_company_never_had_is_dropped_past_its_life_and_never_sent_again(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [800]), payerPresent: true);
        $this->script->misbehave($plugin->name(), 'chargePaymentMethod', 'throw');
        $this->work();
        $this->script->misbehave($plugin->name(), 'getCharge', 'throw');
        $this->travel(2)->hours();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        $this->script->misbehave($plugin->name(), 'getCharge', 'none');
        $this->script->misbehave($plugin->name(), 'chargePaymentMethod', 'none');
        $this->settle();
        $this->work();

        $stored = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::PastLife->value], [$stored->state, $stored->detail]);
        $this->assertSame([], $this->provider->taken, 'Nobody is charged two hours after they walked away.');
    }

    public function test_a_follow_up_that_throws_on_success_keeps_the_payment_and_the_state(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Renewal, static function (Charge $charge): void {
            throw new \RuntimeException('The follow-up failed.');
        });
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1600]));
        $log = $this->recordedLog();

        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count(), 'A payment received is never rolled back.');
        $this->assertTrue($log->has('error', 'A charge\'s follow-up failed after it succeeded; the payment is kept'));
        $this->settle();
        $this->work();
        $this->assertSame([$charge->public_id => 1], $this->provider->taken);
    }

    public function test_a_payment_is_received_on_the_day_its_company_took_it(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $days = $this->app->make(MembershipDays::class);
        $day = $days->dayOf(now()->addDays(2));
        $this->travelTo($days->momentOf($day)->modify('-5 minutes'));
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1200]));
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertNotSame($day, $days->today(), 'It is settled on the next day.');
        $this->assertSame($day, $this->stored(Payment::class)->where('reference', $charge->public_id)->sole()->received_on);
    }

    public function test_a_second_job_run_straight_after_a_call_whose_answer_was_lost_sends_nothing(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [900]));
        $this->script->misbehave($plugin->name(), 'chargePaymentMethod', 'throw');
        $this->work();
        $this->script->misbehave($plugin->name(), 'chargePaymentMethod', 'none');

        $this->dispatchCharge($charge);
        $this->work();

        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state, 'Left to the call that sent it until the setting\'s time has passed.');
        $this->assertSame([], $this->provider->taken);
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame([$charge->public_id => 1], $this->provider->taken);
    }

    #[Group('slow')]
    public function test_the_settling_job_reaches_a_sent_charge_behind_more_stuck_orders_than_one_chunk(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $method = $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, array_fill(0, 501, 100));
        $lines = $this->app->make(LedgerReader::class)->linesOf($invoice);
        DB::transaction(function () use ($payer, $lines): void {
            foreach ($lines as $line) {
                $this->app->make(Charger::class)->chargeSavedPaymentMethod(new ChargeOrder($payer, [$line], PaymentsChargeOrigin::Renewal, 'Dues', false));
            }
        });
        DB::table('jobs')->where('queue', $this->queue)->delete();
        $other = $this->people->person();
        $this->savedFake($other, $plugin);
        $sent = $this->payments->charge($this->ledgerRows->invoice($other, [700]));
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();

        $this->assertSame(1, $this->jobsFor($sent->public_id), 'The sent charge is reached, whatever waits before it.');
        $this->app->make(PaymentMethods::class)->remove($method);
        $this->work();
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->where('state', PaymentsChargeState::Ordered->value)->count(), 'The orders are dropped, and leave nothing waiting for another test.');
    }

    public function test_a_charge_stuck_past_the_setting_s_age_is_reported_at_error_on_each_run(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin, 'pending');
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1000]));
        $this->work();
        $log = $this->recordedLog();

        $this->settle();
        $this->assertSame([], $log->messages('error'));
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->settle();

        $stuck = array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['chargeId'] ?? null) === $charge->public_id);
        $this->assertSame(['A charge cannot be settled and waits for an admin to settle it by hand', 'A charge cannot be settled and waits for an admin to settle it by hand'], array_values(array_map(static fn (array $entry): string => $entry['message'], $stuck)));
    }

    public function test_an_order_whose_description_a_plugin_would_refuse_is_refused_where_it_is_made(): void
    {
        $payer = $this->people->person();
        $lines = $this->app->make(LedgerReader::class)->linesOf($this->ledgerRows->invoice($payer, [100]));

        $this->expectException(\InvalidArgumentException::class);
        new ChargeOrder($payer, $lines, PaymentsChargeOrigin::Renewal, "Dues\nfor the term", false);
    }

    public function test_a_removal_its_company_refuses_for_good_waits_and_is_logged_at_error(): void
    {
        $plugin = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->savedFake($person, $plugin);
        $this->script->misbehave($plugin->name(), 'deletePaymentMethod', 'refuse');
        $log = $this->recordedLog();

        $this->app->make(PaymentMethods::class)->remove($method);
        $this->work();

        $this->assertSame(PaymentsRemovalState::Ordered, $this->stored(MethodRemoval::class)->where('payment_method_id', $method->id)->sole()->state);
        $this->assertTrue($log->has('error', 'A removal was refused by its payment company, and waits for an admin'));
    }

    public function test_a_renewal_and_a_recovery_retry_are_sent_as_recurring_and_no_other_origin_is(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $sent = [];
        foreach (PaymentsChargeOrigin::cases() as $origin) {
            $lines = $this->app->make(LedgerReader::class)->linesOf($this->ledgerRows->invoice($payer, [1200]));
            $charge = DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedPaymentMethod(new ChargeOrder($payer, $lines, $origin, 'Dues', false)));
            $this->assertInstanceOf(Charge::class, $charge);
            $this->work();
            $sent[$origin->value] = $this->provider->recurring[$charge->public_id] ?? null;
        }

        $expected = array_map(static fn (PaymentsChargeOrigin $origin): bool => in_array($origin, [PaymentsChargeOrigin::Renewal, PaymentsChargeOrigin::RecoveryRetry], true), PaymentsChargeOrigin::cases());
        $this->assertSame(array_combine(array_map(static fn (PaymentsChargeOrigin $origin): string => $origin->value, PaymentsChargeOrigin::cases()), $expected), $sent);
    }

    public function test_a_pending_charge_settled_later_moves_money_once(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin, 'pending');
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1400]));
        $this->work();
        $held = $this->provider->charges[$charge->public_id];
        $this->provider->charges[$charge->public_id] = new PaymentCharge($held->referenceId, 'fake-ch-'.$held->referenceId, PaymentStatus::Succeeded, null, $held->amount, $held->at);

        $this->settle();
        $this->dispatchCharge($charge);
        $this->work();

        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame([$charge->public_id => 1], $this->provider->taken);
    }

    /**
     * Place an import source and put it in use, so the invoices it brings are billed there.
     */
    private function importSource(): InstalledPlugin
    {
        $this->swap(HeldRecords::class, new HeldRecords);
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '3',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->enable($name);
    }

    /**
     * Push the worker's job for a charge, as a repeat of it would be.
     *
     * @param  Charge  $charge  The charge.
     */
    private function dispatchCharge(Charge $charge): void
    {
        $this->app->make(Dispatcher::class)->dispatch((new CarryOutCharge($charge->public_id))->onQueue($this->queue));
    }

    /**
     * Record what the follow-up of an origin is told.
     *
     * @param  PaymentsChargeOrigin  $origin  The origin.
     */
    private function followUpsOf(PaymentsChargeOrigin $origin): ToldFollowUps
    {
        $told = new ToldFollowUps;
        $this->app->make(ChargeFollowUps::class)->add($origin, static function (Charge $charge) use ($told): void {
            $told->calls[$charge->public_id][] = $charge->state;
        });

        return $told;
    }
}
