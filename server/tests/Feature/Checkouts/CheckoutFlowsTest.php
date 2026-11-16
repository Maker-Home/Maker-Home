<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Checkouts\CheckoutsState;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Services\CheckoutGuard\CountingCheckoutGuard;
use App\Services\Checkouts\Checkouts;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Services\Recovery\RecoveryReader;
use App\Support\Checkouts\CheckoutPurposes;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Database\Fixtures\CheckoutFixture;
use Illuminate\Support\Facades\DB;

/**
 * What follows a checkout (docs/design.md PAY-1, PAY-2, PAY-9, PAY-16, PAY-24, D130, SEC-12; decisions 19,
 * 23 and 24 of the plan): the worker completes it at its plugin under its reference, and a completion whose
 * answer was lost is settled by reading it with that completion, charging once; one the payer walked away
 * from past its life is dropped unsent; a method the checkout saves becomes the saved one; each outcome
 * is noted to the checkout guard and a paid one tells its purpose; a checkout begun whose transaction
 * rolls back leaves no row; and a pay link's token pays its own case's invoice and no other of the payer's,
 * the method entered replacing the saved one with no reauthentication and another open case of the payer retried on
 * it, while the guard's pause holds it back and never the signed-in payer.
 */
final class CheckoutFlowsTest extends CheckoutsTestCase
{
    public function test_a_completion_whose_answer_was_lost_is_settled_by_reading_it_and_charges_once(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1800]);
        $started = $this->checkouts->invoiceCheckout($invoice, $plugin);
        $this->company->actsWithoutAnswering = ['completeCheckout'];

        $this->checkouts->completed($started, $this->entryOf($started->view->checkout->public_id));
        $this->work();
        $charge = $this->chargeOf($started->view->checkout);
        $this->assertSame(PaymentsChargeState::Sending, $charge->state, 'An outcome not known leaves the charge sent.');
        $this->assertSame(CheckoutsState::Pending, $this->app->make(Checkouts::class)->stateOf($this->fresh($started->view->checkout)));
        $this->assertNotNull($this->fresh($started->view->checkout)->encrypted_entry, 'The entry stays while the charge is not settled.');

        $this->travel($this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS) + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->chargeOf($started->view->checkout)->state);
        $this->assertCount(1, array_filter(array_keys($this->company->charges), static fn (string $reference): bool => $reference === $charge->public_id), 'The company took the charge once.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertNull($this->fresh($started->view->checkout)->encrypted_entry);
    }

    public function test_a_completion_the_payer_walked_away_from_is_dropped_unsent_and_its_entry_cleared(): void
    {
        $plugin = $this->fakePlugin();
        $invoice = $this->ledgerRows->invoice($this->people->person(), [900]);
        $started = $this->checkouts->invoiceCheckout($invoice, $plugin);
        $this->checkouts->completed($started, $this->entryOf($started->view->checkout->public_id));

        $this->travel($this->settings->integer(PaymentsSettings::PAYER_PRESENT_LIFE_SECONDS) + 1)->seconds();
        $this->work();

        $charge = $this->chargeOf($started->view->checkout);
        $this->assertSame(PaymentsChargeState::Dropped, $charge->state);
        $this->assertSame(PaymentsDropReason::PastLife->value, $charge->detail);
        $this->assertSame([], array_values(array_filter(array_keys($this->company->charges), static fn (string $reference): bool => $reference === $charge->public_id)), 'Nothing was sent.');
        $this->assertSame(CheckoutsState::Dropped, $this->app->make(Checkouts::class)->stateOf($this->fresh($started->view->checkout)));
        $this->assertNull($this->fresh($started->view->checkout)->encrypted_entry);
    }

    public function test_a_paid_checkout_that_saves_its_method_makes_it_the_saved_one(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $started = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [1100]), $plugin, CheckoutMethodSaving::Save);

        $this->checkouts->completed($started, $this->entryOf($started->view->checkout->public_id));
        $this->work();

        $saved = $this->app->make(PaymentMethods::class)->savedFor($payer);
        $this->assertInstanceOf(PaymentMethod::class, $saved);
        $this->assertSame($plugin->recordId, $saved->plugin_id);
        $this->assertSame(PaymentsChargeState::Succeeded, $this->chargeOf($started->view->checkout)->state);
    }

    public function test_each_outcome_is_noted_to_the_checkout_guard_and_a_paid_checkout_tells_its_purpose(): void
    {
        $plugin = $this->fakePlugin();
        $paid = [];
        $this->app->make(CheckoutPurposes::class)->add(CheckoutPurpose::Invoices, static function (Checkout $checkout) use (&$paid): void {
            $paid[] = $checkout->public_id;
        });
        $payer = $this->people->person();
        $declined = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [700]), $plugin);
        $this->checkouts->completed($declined, $this->entryOf($declined->view->checkout->public_id, 'payerMustAct'));
        $this->work();
        $this->assertSame(1, $this->declinesOf($payer), 'A signed-in payer\'s decline is counted against the payer.');
        $this->assertSame([], $paid);

        $paying = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [700]), $plugin);
        $this->checkouts->completed($paying, $this->entryOf($paying->view->checkout->public_id));
        $this->work();

        $this->assertSame([$paying->view->checkout->public_id], $paid);
        $this->assertSame(1, $this->declinesOf($payer), 'A paid checkout is no decline.');
    }

    public function test_a_plugin_s_report_of_a_checkout_s_charge_settles_it_once_through_the_worker(): void
    {
        $plugin = $this->fakePlugin();
        $paid = [];
        $this->app->make(CheckoutPurposes::class)->add(CheckoutPurpose::Invoices, static function (Checkout $checkout) use (&$paid): void {
            $paid[] = $checkout->public_id;
        });
        $invoice = $this->ledgerRows->invoice($this->people->person(), [1800]);
        $started = $this->checkouts->invoiceCheckout($invoice, $plugin);
        $this->checkouts->completed($started, $this->entryOf($started->view->checkout->public_id, 'pending'));
        $this->work();
        $charge = $this->chargeOf($started->view->checkout);
        $this->assertSame(PaymentsChargeState::Pending, $charge->state);
        $this->assertNull($charge->payment_method_id, 'The checkout saved no method.');
        $this->company->settle($charge->public_id, new \DateTimeImmutable);
        $report = new PaymentReport(PaymentReportType::Charge, 'fake-ch-'.$charge->public_id, new \DateTimeImmutable('-1 minute'), $charge->public_id, null, PaymentOutcome::Succeeded, amount: new Money(1800, self::CURRENCY));

        $this->report($plugin, $report, $report);
        $this->assertSame(PaymentsChargeState::Pending, $charge->refresh()->state, 'The report is a prompt: nothing is settled in the call.');
        $this->assertGreaterThan(0, $this->jobsFor($charge->public_id));
        $this->work();
        $this->report($plugin, $report);
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $charge->refresh()->state);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count(), 'The charge is paid once.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame([$started->view->checkout->public_id], $paid, 'The paid checkout tells its purpose once.');
        $this->assertSame(0, $this->jobsFor($charge->public_id), 'A settled charge is not handed back.');
    }

    public function test_a_checkout_begun_whose_transaction_rolls_back_leaves_no_row(): void
    {
        $plugin = $this->fakePlugin();
        $invoice = $this->ledgerRows->invoice($this->people->person(), [700]);

        DB::beginTransaction();
        $started = $this->checkouts->invoiceCheckout($invoice, $plugin);
        DB::rollBack();

        $this->assertSame(0, $this->stored(Checkout::class)->where('public_id', $started->view->checkout->public_id)->count());
        $this->assertArrayHasKey($started->view->checkout->charge_reference, $this->company->checkouts, 'It was begun at the plugin, where it runs out by itself.');
        $this->assertSame(0, $this->waiting());
    }

    public function test_a_completion_whose_transaction_rolls_back_leaves_no_charge_no_job_and_no_entry(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $started = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [700]), $plugin);
        $hooks = count($this->hooks->announced);

        DB::beginTransaction();
        $this->checkouts->completed($started, $this->entryOf($started->view->checkout->public_id));
        DB::rollBack();

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting());
        $this->assertSame($hooks, count($this->hooks->announced));
        $this->assertNull($this->fresh($started->view->checkout)->encrypted_entry);
        $this->assertNull($this->fresh($started->view->checkout)->completed_at);
    }

    public function test_a_pay_links_token_pays_its_own_case_s_invoice_the_method_entered_is_saved_and_another_case_is_retried(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $old = $this->savedFake($payer, $plugin, 'tryAgainLater');
        $invoice = $this->ledgerRows->invoice($payer, [2100], InvoiceLineType::ServiceTerm, forId: $this->unknownId()->value);
        $other = $this->ledgerRows->invoice($payer, [900], InvoiceLineType::ServiceTerm, forId: $this->unknownId()->value);
        $failed = $this->payments->charge($invoice);
        $otherFailed = $this->payments->charge($other);
        $this->work();
        $case = $this->openCase($invoice, $failed->refresh());
        $otherCase = $this->openCase($other, $otherFailed->refresh());
        $token = $this->linkToken($case);

        $this->start($other, $plugin, $token)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->start($this->ledgerRows->invoice($payer, [300]), $plugin, $token)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $started = $this->start($invoice, $plugin, $token, ['saveMethod' => true])->assertStatus(201)->assertJsonPath('checkout.savesMethod', true);
        $id = (string) $started->json('checkout.id');
        $this->assertSame(CheckoutMethodSaving::Replace, $this->checkoutOf($id)->method_saving);
        $this->assertNotNull($this->checkoutOf($id)->attempt_link, 'Attempts through a link are counted against the link.');
        $this->complete($id, (string) $started->json('secret'))->assertStatus(202);
        $this->work();

        $ledger = $this->app->make(LedgerReader::class);
        $this->assertSame(0, $ledger->view($invoice)->owed());
        $now = $this->app->make(PaymentMethods::class)->savedFor($payer);
        $this->assertInstanceOf(PaymentMethod::class, $now);
        $this->assertNotSame($old->id, $now->id);
        $this->assertNotNull($this->stored(PaymentMethod::class)->whereKey($old->id)->sole()->ended_at);
        $reader = $this->app->make(RecoveryReader::class);
        $this->assertSame(RecoveryCaseStanding::Recovered, $reader->standing($case));
        $this->assertSame(0, $ledger->view($other)->owed(), 'The other open case is retried on the method saved now.');
        $this->assertSame(RecoveryCaseStanding::Recovered, $reader->standing($otherCase));
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->where('state', PaymentsChargeState::Succeeded->value)->where('payment_method_id', $now->id)->whereNot('id', $this->chargeOf($this->checkoutOf($id))->id)->count(), 'The other case is charged once, of the new method.');
    }

    public function test_a_paused_checkout_holds_back_a_pay_link_and_never_the_signed_in_payer(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [500], InvoiceLineType::ServiceTerm, forId: $this->unknownId()->value);
        $token = $this->linkToken($this->openCase($invoice, null));
        [$member, $as] = $this->signedIn();
        DB::transaction(fn (): mixed => $this->app->make(CheckoutPauses::class)->pauseByHand('A test pauses checkout.'));
        try {
            $this->start($invoice, $plugin, $token)->assertStatus(503)->assertJsonPath('error.code', 'checkoutPaused');
            $this->start($this->ledgerRows->invoice($member, [500]), $plugin, $as)->assertStatus(201);
        } finally {
            DB::transaction(function (): void {
                $this->app->make(CheckoutPauses::class)->resume();
            });
        }

        $this->assertSame(0, $this->stored(Checkout::class)->where('person_id', $payer->id)->count());
        // Paid, so the case is over and its messages are due to nobody when a later test runs the steps.
        $this->ledgerRows->pay($invoice);
    }

    /**
     * Hand reports over as the incoming call's worker does: inside a transaction, with the plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call carried them.
     * @param  PaymentReport  ...$reports  The reports.
     */
    private function report(InstalledPlugin $plugin, PaymentReport ...$reports): void
    {
        DB::transaction(function () use ($plugin, $reports): void {
            foreach ($reports as $report) {
                $this->app->make(PaymentReports::class)->record($plugin, $report);
            }
        });
    }

    /**
     * A case opened for every unpaid line of an invoice, as the follow-up of a failed charge opens one.
     *
     * @param  Invoice  $invoice  The invoice whose lines were not paid.
     * @param  ?Charge  $charge  The charge that failed; null for a payer with no saved method.
     */
    private function openCase(Invoice $invoice, ?Charge $charge): RecoveryCase
    {
        $ledger = $this->app->make(LedgerReader::class);
        $lines = $ledger->linesOf($invoice);
        $cause = $charge?->failure_reason === null ? RecoveryCause::NoSavedMethod : RecoveryCause::ofFailure($charge->failure_reason);
        $opening = new RecoveryOpening($lines[0]->type, $lines[0]->for_record, $ledger->view($invoice)->payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $lines), $cause, $charge?->public_id);
        $caseId = DB::transaction(fn (): string|Refusal => $this->app->make(RecoveryCases::class)->open($opening));
        $this->assertIsString($caseId);
        $case = $this->app->make(RecoveryReader::class)->find($caseId);
        $this->assertInstanceOf(RecoveryCase::class, $case);

        return $case;
    }

    /**
     * The headers of a case's pay link's token, exchanged through the operation.
     *
     * @param  RecoveryCase  $case  The case the link pays.
     * @return array<string, string>
     */
    private function linkToken(RecoveryCase $case): array
    {
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::PayOverdue, $case->public_id);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }
        $response = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * How many declines are counted against a signed-in payer, as the checkout guard counts one.
     *
     * @param  Person  $payer  The payer.
     */
    private function declinesOf(Person $payer): int
    {
        $source = $this->app->make(CountingCheckoutGuard::class)->sources(new CheckoutAttempt(CheckoutFixture::ADDRESS, payerPersonId: $payer->public_id), null)[0];

        return (int) DB::table('checkout_attempt_counts')->where('source_type', $source->type->value)->where('source_key', $source->key)->sum('declines');
    }

    /**
     * The charge a checkout ordered.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    private function chargeOf(Checkout $checkout): Charge
    {
        return $this->stored(Charge::class)->where('public_id', $this->fresh($checkout)->charge_reference)->sole();
    }

    /**
     * A checkout as stored now.
     *
     * @param  Checkout  $checkout  The checkout.
     */
    private function fresh(Checkout $checkout): Checkout
    {
        return $this->checkoutOf($checkout->public_id);
    }
}
