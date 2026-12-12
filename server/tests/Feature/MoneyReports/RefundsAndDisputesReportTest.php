<?php

declare(strict_types=1);

namespace Tests\Feature\MoneyReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\Dispute;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\Money\AccountingExportReport;
use App\Services\Reports\Money\RefundsAndDisputesReport;
use App\Support\Billing\Term;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;

/**
 * Refunds and disputes, and the payment company's references in the accounting file (docs/design.md
 * REP-4, PAY-10, PAY-11, PAY-15, D310), over payments a fake plugin took: a refund ordered here counts on
 * the day it went back, with the company's id for it; a dispute still open is a row of its own with what
 * it names; a lost dispute is the refund it took, with the dispute's id and its status, and no row of its
 * own. Each figure is worked out by hand; a row is found by its own reference, since the run's database
 * keeps what other tests left.
 */
final class RefundsAndDisputesReportTest extends PaymentReportsTestCase
{
    public function test_a_refund_counts_on_its_day_an_open_dispute_is_a_row_and_a_lost_one_is_its_refund(): void
    {
        $refunded = $this->paid([1800]);
        $order = $this->confirmed($refunded['payment'], 600);
        $this->work();
        $order = $this->fresh($order);
        $this->assertSame(PaymentReportsRefundState::Succeeded, $order->state);

        $open = $this->paid([1800]);
        $openReference = $this->dispute($open, PaymentDisputeState::Opened);
        $lost = $this->paid([1800]);
        $lostReference = $this->dispute($lost, PaymentDisputeState::Lost);

        $days = $this->app->make(MembershipDays::class);
        $today = $days->today();
        $query = new ReportQuery($today, $today, $days->momentOf($today));
        $rows = $this->app->make(RefundsAndDisputesReport::class)->rows($query, 100000);

        $this->assertSame([[(string) $order->given_back_on, 'Refund', 'Refund Payer', 'Refund Payer', $refunded['payment']->reference, $order->public_id, 'A sample refund.', 600, null, null, null]], $this->ofPayment($rows, $refunded['payment']->reference));
        $this->assertSame([[$today, 'Dispute', 'Refund Payer', 'Refund Payer', $open['payment']->reference, null, null, null, $openReference, 'Open', 1800]], $this->ofPayment($rows, $open['payment']->reference));
        $lostRefund = $this->stored(Refund::class)->where('payment_id', $lost['payment']->id)->sole();
        $this->assertSame([[$today, 'Refund', 'Refund Payer', 'Refund Payer', $lost['payment']->reference, $lostRefund->reference, $lostRefund->reason, 1800, $lostReference, 'Lost', null]], $this->ofPayment($rows, $lost['payment']->reference), 'A lost dispute is the refund it took, and no row of its own.');

        $file = $this->app->make(AccountingExportReport::class)->rows($query, 100000);
        $orderRows = array_values(array_filter($file, static fn (ReportRowValues $row): bool => $row->cells['reference'] === $order->public_id));
        $this->assertSame([[$order->provider_reference, -600]], array_map(static fn (ReportRowValues $row): array => [$row->cells['providerReference'], $row->cells['amount'] instanceof Money ? $row->cells['amount']->amount : null], $orderRows), 'The refund of an untaxed fee is one row, with the company\'s id for it.');
        $paidRows = array_values(array_filter($file, static fn (ReportRowValues $row): bool => $row->cells['reference'] === $refunded['payment']->reference));
        $this->assertSame([[$refunded['charge']->provider_reference, 'Online', 1800]], array_map(static fn (ReportRowValues $row): array => [$row->cells['providerReference'], $row->cells['method'], $row->cells['amount'] instanceof Money ? $row->cells['amount']->amount : null], $paidRows));
        $lostRows = array_values(array_filter($file, static fn (ReportRowValues $row): bool => $row->cells['reference'] === $lostRefund->reference));
        $this->assertNotSame([], $lostRows);
        foreach ($lostRows as $row) {
            $this->assertSame($lostReference, $row->cells['providerReference'], 'A lost dispute\'s refund carries the dispute\'s id at the company.');
        }
    }

    public function test_a_refund_made_at_the_company_and_a_dispute_lost_count_on_the_day_the_company_says_they_happened(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $yesterday = Term::addDays($days->today(), -1);
        // The last moment of yesterday by the organization's clock, reported once today has begun.
        $late = $days->momentOf($yesterday);

        $atProvider = $this->paid([1800]);
        $this->report($atProvider['plugin'], new PaymentReport(PaymentReportType::Refund, 'fake-re-'.bin2hex(random_bytes(6)), $late, null, $atProvider['charge']->provider_reference, PaymentStatus::Succeeded, amount: new Money(700, self::CURRENCY)));
        $refund = $this->stored(Refund::class)->where('payment_id', $atProvider['payment']->id)->sole();
        $this->assertSame($yesterday, (string) $refund->given_back_on);

        $lost = $this->paid([1800]);
        $this->report($lost['plugin'], new PaymentReport(PaymentReportType::Dispute, 'fake-dp-'.bin2hex(random_bytes(6)), $late, chargeProviderReference: $lost['charge']->provider_reference, amount: new Money(1800, self::CURRENCY), disputeStatus: PaymentDisputeState::Lost));
        $lostRefund = $this->stored(Refund::class)->where('payment_id', $lost['payment']->id)->sole();
        $this->assertSame($yesterday, (string) $lostRefund->given_back_on);

        $query = new ReportQuery($yesterday, $yesterday, $days->momentOf($yesterday));
        $rows = $this->app->make(RefundsAndDisputesReport::class)->rows($query, 100000);
        $this->assertSame([[$yesterday, 700]], array_map(static fn (array $row): array => [$row[0], $row[7]], $this->ofPayment($rows, $atProvider['payment']->reference)));
        $this->assertSame([[$yesterday, 1800]], array_map(static fn (array $row): array => [$row[0], $row[7]], $this->ofPayment($rows, $lost['payment']->reference)));
    }

    /**
     * Report a dispute of a payment the fake plugin took, as its company would, at the test's moment and so
     * on its day, and the dispute's id there.
     *
     * @param  array{payment: Payment, charge: Charge, invoice: Invoice, plugin: InstalledPlugin, payer: Person}  $paid  The payment.
     * @param  PaymentDisputeState  $state  Where it stands.
     */
    private function dispute(array $paid, PaymentDisputeState $state): string
    {
        $reference = 'fake-dp-'.bin2hex(random_bytes(6));
        $this->report($paid['plugin'], new PaymentReport(PaymentReportType::Dispute, $reference, CarbonImmutable::now(), chargeProviderReference: $paid['charge']->provider_reference, amount: new Money(1800, self::CURRENCY), disputeStatus: $state));
        $this->assertSame(1, $this->stored(Dispute::class)->where('provider_reference', $reference)->count());

        return $reference;
    }

    /**
     * The rows of one payment, by its reference, without the payer's id and each amount in minor units.
     *
     * @param  list<ReportRowValues>  $rows  The rows.
     * @param  string  $reference  The payment's reference.
     * @return list<list<string|int|bool|null>>
     */
    private function ofPayment(array $rows, string $reference): array
    {
        $mine = array_values(array_filter($rows, static fn (ReportRowValues $row): bool => $row->cells['payment'] === $reference));

        return array_map(static fn (ReportRowValues $row): array => array_values(array_map(static fn (mixed $cell): mixed => $cell instanceof Money ? $cell->amount : $cell, $row->cells)), $mine);
    }
}
