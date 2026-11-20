<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\Billing\BillingSchedule;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Payments\ChargeWorker;
use App\Support\Billing\BillingDay;
use Carbon\CarbonImmutable;
use Tests\Feature\Recovery\RefundedRenewalCaseTest;

/**
 * A renewal whose membership's handler throws when its term is paid (docs/design.md PAY-24, PAY-8): the
 * payment is kept whole as a credit awaiting a decision and refunded at once to the card that paid, by
 * nobody, so nothing is held. The invoice still owes. The next run of the schedule bills nothing more for
 * that term, since a term invoiced is due no more, and the charge that succeeded opens no case of its own:
 * the daily job of unpaid invoices follows the term up ({@see RefundedRenewalCaseTest}).
 */
final class UnappliedRenewalRefundTest extends BillingTestCase
{
    public function test_a_renewal_whose_handler_throws_is_refunded_at_once_and_its_invoice_still_owes(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        // The membership's own handler of a term paid is set aside for one that throws.
        $this->app->instance(PaidLineHandlers::class, new PaidLineHandlers);
        foreach ([Ledger::class, ChargeWorker::class, BillingSchedule::class, RefundOrders::class, RefundWorker::class] as $holdsLedger) {
            $this->app->forgetInstance($holdsLedger);
        }
        $this->handlerOf(InvoiceLineType::MembershipTerm)->throws = true;
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);

        $this->runHour();

        [$renewal] = $this->renewals($payer);
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $charge->state);
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $order = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([PaymentReportsRefundState::Succeeded, null, 2500, 2500], [$order->state, $order->ordered_by_person_id, $order->amount, $order->credit_amount]);
        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([2500, 0], [(int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'), $this->stored(RefundLine::class)->where('refund_id', $refund->id)->count()]);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'Told once; no receipt.');
        $this->assertSame([], $this->noticesQueued($refund->public_id), 'No refund.made.');
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->view($renewal)->owed(), 'The invoice still owes.');

        $this->onDay(CarbonImmutable::parse($due)->addDay()->format('Y-m-d'));
        $this->runHour();

        $this->assertCount(1, $this->renewals($payer), 'The next run raises nothing more for the term.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'And charges nothing.');
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->view($renewal)->owed());
        $this->assertSame([], $this->cases->opened, 'The charge that succeeded opens no case of its own.');
    }
}
