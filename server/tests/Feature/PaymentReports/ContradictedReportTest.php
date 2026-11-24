<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Payments\Charge;
use App\Services\Ledger\LedgerReader;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A report of the payment company that contradicts a settled charge (docs/design.md PAY-16, INT-16): it
 * is recorded on the charge and logged at error on every run of the settling job until an admin settles
 * the charge by hand, which clears it. One recorded as succeeded and then reported failed, settled as not
 * taken, gives the whole payment back on the ledger; one dropped and then reported succeeded, settled as
 * taken, records its payment.
 */
final class ContradictedReportTest extends PaymentReportsTestCase
{
    public function test_a_charge_that_succeeded_reported_failed_is_kept_logged_each_run_and_settled_as_not_taken_gives_the_payment_back(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1800]));
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->charge($charge)->state);

        $this->report($plugin, $this->chargeReport($charge, PaymentOutcome::Failed));

        $this->assertSame(PaymentOutcome::Failed, $this->charge($charge)->reported_outcome);
        $this->assertNotNull($this->charge($charge)->reported_at);
        $log = $this->recordedLog();
        $this->settle();
        $this->settle();
        $this->assertCount(2, array_filter($log->messages('error'), static fn (string $message): bool => str_contains($message, 'contradicts how a charge was settled')), 'Logged at error on each run.');

        $this->settleByHand($charge, ['outcome' => 'notTaken'])->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $refunds = $this->stored(Refund::class)->where('payment_id', $payment->id)->get();
        $this->assertCount(1, $refunds, 'The whole payment is given back on the ledger.');
        $this->assertSame(1800, $this->app->make(LedgerReader::class)->refundTotal($refunds->sole()));
        $this->assertNull($this->charge($charge)->reported_outcome);
        $this->assertNull($this->charge($charge)->reported_at);
    }

    public function test_a_dropped_charge_reported_succeeded_and_settled_as_taken_records_its_payment(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1800]);
        $charge = $this->payments->charge($invoice);
        $this->ledgerRows->pay($invoice, 1800);
        $this->work();
        $this->assertSame(PaymentsChargeState::Dropped, $this->charge($charge)->state);

        $this->report($plugin, $this->chargeReport($charge, PaymentOutcome::Succeeded));
        $this->assertSame(PaymentOutcome::Succeeded, $this->charge($charge)->reported_outcome);

        $this->settleByHand($charge, ['outcome' => 'taken', 'companyReference' => 'fake-ch-'.$charge->public_id, 'takenOn' => $this->ledgerRows->day(0)])
            ->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count(), 'The money taken is on the ledger.');
        $this->assertNull($this->charge($charge)->reported_outcome);
    }

    public function test_a_report_that_agrees_with_a_settled_charge_records_nothing(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1800]));
        $this->work();

        $this->report($plugin, $this->chargeReport($charge, PaymentOutcome::Succeeded));

        $this->assertNull($this->charge($charge)->reported_outcome);
    }

    /**
     * Settle a charge by hand through the operation, as an admin who confirmed it is them.
     *
     * @param  Charge  $charge  The charge.
     * @param  array<string, string>  $body  What the admin states.
     * @return TestResponse<Response>
     */
    private function settleByHand(Charge $charge, array $body): TestResponse
    {
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;

        return $this->callOperationFromRead('POST', '/api/v1/charges/'.$charge->public_id.'/settle', $body, [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value]);
    }

    /**
     * A report of a charge, as the company sends it.
     *
     * @param  Charge  $charge  The charge.
     * @param  PaymentOutcome  $outcome  What it says.
     */
    private function chargeReport(Charge $charge, PaymentOutcome $outcome): PaymentReport
    {
        return new PaymentReport(PaymentReportType::Charge, 'fake-ch-'.$charge->public_id, new \DateTimeImmutable('-1 minute'), $charge->public_id, null, $outcome, $outcome === PaymentOutcome::Failed ? PaymentFailureReason::CompanyFault : null);
    }

    /**
     * A charge as stored now.
     *
     * @param  Charge  $charge  The charge.
     */
    private function charge(Charge $charge): Charge
    {
        return $this->stored(Charge::class)->whereKey($charge->id)->sole();
    }
}
