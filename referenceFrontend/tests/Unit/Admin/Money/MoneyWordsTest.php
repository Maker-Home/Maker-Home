<?php

declare(strict_types=1);

namespace Tests\Unit\Admin\Money;

use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerInvoiceType;
use App\ApiClient\LedgerLineState;
use App\ApiClient\LedgerOutsideMethod;
use App\ApiClient\LedgerPaymentMethod;
use App\ApiClient\LedgerPayoutOrderState;
use App\ApiClient\Money;
use App\ApiClient\PaymentDisputeState;
use App\ApiClient\PaymentFailureReason;
use App\ApiClient\PaymentOutcome;
use App\ApiClient\PaymentReportsRefundState;
use App\ApiClient\PaymentsChargeState;
use App\ApiClient\PurchaseState;
use App\ApiClient\PurchaseType;
use App\Support\Admin\MoneyWords;
use PHPUnit\Framework\TestCase;

/**
 * The words of the admin's money screens (docs/design.md PAY-5, PAY-10, PAY-11, PAY-16): every amount as
 * money reads, and every state, method and type in a treasurer's words, none of them a value of code.
 */
final class MoneyWordsTest extends TestCase
{
    public function test_an_amount_reads_as_money_and_never_as_a_count_of_cents(): void
    {
        $this->assertSame('$50.00', MoneyWords::money(new Money(5000, 'USD')));
        $this->assertSame('$0.05', MoneyWords::money(new Money(5, 'USD')));
        $this->assertSame('-$5.00', MoneyWords::money(new Money(-500, 'USD')));
        $this->assertSame('2,500 JPY', MoneyWords::money(new Money(2500, 'JPY')));
        $this->assertTrue(MoneyWords::isNothing(new Money(0, 'USD')));
        $this->assertFalse(MoneyWords::isNothing(new Money(1, 'USD')));
    }

    public function test_every_case_of_every_list_has_words_of_its_own_and_none_is_its_value(): void
    {
        $lists = [
            [LedgerPaymentMethod::cases(), MoneyWords::method(...)],
            [LedgerOutsideMethod::cases(), MoneyWords::outsideMethod(...)],
            [LedgerInvoiceState::cases(), MoneyWords::invoiceState(...)],
            [LedgerInvoiceType::cases(), MoneyWords::invoiceType(...)],
            [LedgerLineState::cases(), MoneyWords::lineState(...)],
            [InvoiceLineType::cases(), MoneyWords::lineType(...)],
            [PaymentsChargeState::cases(), MoneyWords::chargeState(...)],
            [PaymentReportsRefundState::cases(), MoneyWords::refundState(...)],
            [PaymentFailureReason::cases(), MoneyWords::failure(...)],
            [PaymentDisputeState::cases(), MoneyWords::disputeState(...)],
            [LedgerPayoutOrderState::cases(), MoneyWords::payoutState(...)],
            [PurchaseType::cases(), MoneyWords::purchaseType(...)],
            [PurchaseState::cases(), MoneyWords::purchaseState(...)],
        ];
        foreach ($lists as [$cases, $words]) {
            $seen = [];
            foreach ($cases as $case) {
                $said = $words($case);
                $this->assertNotSame($case->value, $said);
                $this->assertDoesNotMatchRegularExpression('/[a-z][A-Z]/', $said, $said.' reads as code.');
                $seen[] = $said;
            }
            $this->assertSame(count($cases), count(array_unique($seen)), 'No two cases read the same.');
        }
        $this->assertSame('Not charged', MoneyWords::chargeState(PaymentsChargeState::Dropped));
        $this->assertSame('Waiting for your confirmation', MoneyWords::refundState(PaymentReportsRefundState::AwaitingConfirmation));
        $this->assertSame('Card or online', MoneyWords::method(LedgerPaymentMethod::Plugin));
    }

    public function test_a_value_a_newer_server_sends_reads_as_its_key_in_words(): void
    {
        $this->assertSame('Paid by phone', MoneyWords::method('paidByPhone'));
        $this->assertSame('On hold', MoneyWords::chargeState('onHold'));
    }

    public function test_only_a_charge_or_refund_sent_or_pending_may_be_stuck_and_only_an_open_or_lost_dispute_stops_a_refund(): void
    {
        foreach (PaymentsChargeState::cases() as $state) {
            $this->assertSame(in_array($state, [PaymentsChargeState::Sending, PaymentsChargeState::Pending], true), MoneyWords::chargeMayBeStuck($state), $state->value);
            $this->assertSame(in_array($state, [PaymentsChargeState::Ordered, PaymentsChargeState::Sending, PaymentsChargeState::Pending], true), MoneyWords::chargeWaits($state), $state->value);
        }
        foreach (PaymentReportsRefundState::cases() as $state) {
            $this->assertSame(in_array($state, [PaymentReportsRefundState::Sending, PaymentReportsRefundState::Pending], true), MoneyWords::refundMayBeStuck($state), $state->value);
        }
        $this->assertTrue(MoneyWords::disputeStopsRefunds(PaymentDisputeState::Opened));
        $this->assertTrue(MoneyWords::disputeStopsRefunds(PaymentDisputeState::Lost));
        $this->assertFalse(MoneyWords::disputeStopsRefunds(PaymentDisputeState::Won));
    }

    public function test_a_contradicting_report_names_what_it_is_about_and_what_it_said(): void
    {
        $this->assertSame('A later report from the payment company says this refund failed, which is not how it was settled here.', MoneyWords::reported(PaymentOutcome::Failed, true));
        $this->assertSame('A later report from the payment company says this charge went through, which is not how it was settled here.', MoneyWords::reported(PaymentOutcome::Succeeded, false));
    }

    public function test_an_overdue_invoice_draws_a_warning_badge_whatever_it_stands_at(): void
    {
        $this->assertSame('badge bg-danger-lt', MoneyWords::invoiceBadge(LedgerInvoiceState::PartPaid, true));
        $this->assertSame('badge bg-success-lt', MoneyWords::invoiceBadge(LedgerInvoiceState::Paid));
    }
}
