<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * Every refund a payment company makes is on the ledger, and so is a lost dispute (docs/design.md PAY-10,
 * PAY-11): a lost dispute is a refund that names it, written once; a won one writes nothing; what the lines
 * and the payment's credit cannot take is kept as an amount not applied, and logged; a refund at the company
 * after a void is taken from the void's credit; and a payment whose dispute is open or lost is not refunded
 * here.
 */
final class LostDisputeTest extends PaymentReportsTestCase
{
    public function test_a_lost_dispute_writes_one_refund_that_names_it_a_second_report_none_and_a_won_one_none(): void
    {
        $paid = $this->paid([1800]);
        $chargeReference = (string) $paid['charge']->provider_reference;

        $this->report($paid['plugin'], $this->disputeReport($chargeReference, PaymentDisputeState::Opened, '-3 hours'));
        $this->report($paid['plugin'], $this->disputeReport($chargeReference, PaymentDisputeState::Lost, '-2 hours'));
        $this->report($paid['plugin'], $this->disputeReport($chargeReference, PaymentDisputeState::Lost, '-1 hour'));

        $dispute = $this->stored(Dispute::class)->where('charge_id', $paid['charge']->id)->sole();
        $refund = $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->sole();
        $this->assertSame([$dispute->id, 'dispute:'.$dispute->public_id, 0], [$refund->dispute_id, $refund->reference, $refund->unapplied_amount]);
        $this->assertSame(1800, (int) $this->stored(RefundLine::class)->where('refund_id', $refund->id)->sum('amount'));
        $this->assertSame(1, $this->hooksAbout('payment.refunded', 'refundId', $refund->public_id));
        [, $as] = $this->admin();
        $this->callOperation('GET', '/api/v1/payments/'.$paid['payment']->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('refunded.amount', 1800)->assertJsonPath('refunds.0.disputeId', $dispute->public_id)->assertJsonPath('refunds.0.unappliedAmount.amount', 0);

        $won = $this->paid([900]);
        $this->report($won['plugin'], $this->disputeReport((string) $won['charge']->provider_reference, PaymentDisputeState::Opened, '-2 hours'));
        $this->report($won['plugin'], $this->disputeReport((string) $won['charge']->provider_reference, PaymentDisputeState::Won, '-1 hour'));
        $this->assertSame(0, $this->stored(Refund::class)->where('payment_id', $won['payment']->id)->count());
    }

    public function test_a_payment_refunded_whole_and_then_lost_keeps_the_amount_as_not_applied_and_logs_it_once(): void
    {
        $paid = $this->paid([1800]);
        $this->confirmed($paid['payment'], 1800);
        $this->work();
        $log = $this->recordedLog();
        $this->app->forgetInstance(Ledger::class);
        $this->forgetWorkers();

        $this->report($paid['plugin'], $this->disputeReport((string) $paid['charge']->provider_reference, PaymentDisputeState::Lost, '-1 hour'));
        $this->report($paid['plugin'], $this->disputeReport((string) $paid['charge']->provider_reference, PaymentDisputeState::Lost, '-1 minute'));

        $lost = $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->whereNotNull('dispute_id')->sole();
        $this->assertSame(1800, $lost->unapplied_amount);
        $this->assertSame(0, $this->stored(RefundLine::class)->where('refund_id', $lost->id)->count());
        $this->assertCount(1, array_filter($log->messages('error'), static fn (string $message): bool => str_contains($message, 'not applied')));
    }

    public function test_a_refund_at_the_company_after_a_void_is_taken_from_the_voids_credit(): void
    {
        $paid = $this->paid([1800]);
        [$line] = $this->linesOf($paid['invoice']);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($paid['invoice'], $line, LedgerAdjustmentType::Void, 1800, 'Class canceled.', ActedBy::system()));
        $this->assertSame(1800, $this->app->make(LedgerReader::class)->balance($paid['payer'])->inCredit->amount);

        $this->report($paid['plugin'], new PaymentReport(PaymentReportType::Refund, 'fake-re-after-void', new \DateTimeImmutable('-1 minute'), null, $paid['charge']->provider_reference, PaymentStatus::Succeeded, amount: new Money(1800, self::CURRENCY)));

        $refund = $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->sole();
        $this->assertSame([1800, 0], [(int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'), $refund->unapplied_amount]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->balance($paid['payer'])->inCredit->amount, 'The credit the void left went back to the card.');
    }

    public function test_a_payment_whose_dispute_is_open_or_lost_is_not_refunded_here(): void
    {
        $paid = $this->paid([1800]);
        $this->report($paid['plugin'], $this->disputeReport((string) $paid['charge']->provider_reference, PaymentDisputeState::Opened, '-1 hour'));
        [$admin, $as] = $this->admin();

        $refused = $this->orders()->order($paid['payment'], new Money(100, self::CURRENCY), null, 'Back.', ActedBy::person($admin));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::PaymentDisputed, $refused->code);
        $this->callOperationFromRead('POST', '/api/v1/payments/'.$paid['payment']->public_id.'/refundOrders', ['amount' => ['amount' => 100, 'currency' => self::CURRENCY], 'reason' => 'Back.'], [...$as, ...$this->key()])
            ->assertStatus(409)->assertJsonPath('error.code', 'paymentDisputed');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->count());

        $won = $this->paid([900]);
        $this->report($won['plugin'], $this->disputeReport((string) $won['charge']->provider_reference, PaymentDisputeState::Won, '-1 hour'));
        $this->assertInstanceOf(RefundOrder::class, $this->orders()->order($won['payment'], new Money(100, self::CURRENCY), null, 'Back.', ActedBy::person($admin)), 'A won dispute holds nothing back.');
    }

    /**
     * A report of a dispute of a charge.
     *
     * @param  string  $chargeProviderReference  The company's own id for the charge.
     * @param  PaymentDisputeState  $status  Where it stands.
     * @param  string  $when  When, relative to now.
     */
    private function disputeReport(string $chargeProviderReference, PaymentDisputeState $status, string $when): PaymentReport
    {
        return new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $chargeProviderReference), new \DateTimeImmutable($when), chargeProviderReference: $chargeProviderReference, amount: new Money(1800, self::CURRENCY), disputeStatus: $status);
    }
}
