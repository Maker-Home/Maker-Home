<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\PlanTerm;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\RefundOrders;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\LineFigures;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use App\Support\Stubs\RenewalHolds;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * A paid term whose money all went back is not paid (docs/design.md PAY-7, PAY-10, PAY-42, R567, P6): a
 * renewal paid by card and then voided whole, or given back whole by a void and a refund in either order,
 * loses its span exactly as one refunded whole with the day moved back does, so the paid-through day moves
 * back, the renewal is held as voided, the term is not invoiced again, and a later change of plan is refused
 * as for a term not paid, giving nothing back. A void of part leaves the span, and a change then gives back
 * only the rest. A refund that comes first is taken off what the line stands at once: a void of the same
 * amount after it gives nothing more back.
 */
final class TermGivenBackWholeTest extends BillingTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::PlanChangeCharge, fn (): PlanChangePaidLines => $this->app->make(PlanChangePaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::MembershipChange, function (Charge $charge): void {
            $this->app->make(MembershipPlanChanges::class)->chargeEnded($charge);
        });
    }

    public function test_a_paid_term_voided_whole_is_not_paid_its_renewal_is_held_and_a_change_of_plan_is_refused_giving_nothing_back(): void
    {
        $renewed = $this->renewed();
        $this->assertSame($renewed['through'], $this->paidThrough($renewed['membership']));

        $voided = $this->ledger()->adjust($renewed['invoice'], $renewed['line'], LedgerAdjustmentType::Void, 2500, 'Charged by mistake.', ActedBy::system());

        $this->assertInstanceOf(InvoiceAdjustment::class, $voided);
        $this->assertSame($renewed['before'], $this->paidThrough($renewed['membership']), 'The paid-through day moves back to before the term.');
        $this->assertSame([RenewalHoldReason::TermVoided], $this->app->make(RenewalHolds::class)->heldFor($renewed['membership'], $renewed['due']));
        $this->assertSame(2500, $this->givenBackAsCredit($renewed['line']), 'The money comes back as credit, once.');
        $this->onDay(MembershipTermDays::after($renewed['due'], 1));
        $this->runHour();
        $this->assertCount(1, $this->renewals($renewed['payer']), 'The term is not invoiced again.');

        $toPlan = $this->planOf(PlanTerm::Monthly, 4000);
        $changed = $this->app->make(MembershipPlanChanges::class)->change($renewed['membership'], $toPlan, null, MembershipTermDays::after($renewed['due'], 1), null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $renewed['membership'], $toPlan, null), ActedBy::person($renewed['payer']), false, true);

        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame(RefusalCode::NotInGoodStanding, $changed->code, 'A term not paid is not changed.');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $renewed['membership']->id)->count());
        $this->assertSame(2500, $this->givenBackAsCredit($renewed['line']), 'Nothing more is given back.');
        $this->assertSame(0, $this->stored(InvoiceLine::class)->where('gives_back_of_line_id', $renewed['line']->id)->count());
    }

    public function test_a_part_void_leaves_the_term_paid_and_a_change_gives_back_only_the_rest(): void
    {
        $renewed = $this->renewed();
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($renewed['invoice'], $renewed['line'], LedgerAdjustmentType::Void, 1000, 'A part taken back.', ActedBy::system()));
        $this->assertSame($renewed['through'], $this->paidThrough($renewed['membership']), 'A part void leaves the span.');
        $this->assertSame([], $this->app->make(RenewalHolds::class)->heldFor($renewed['membership'], $renewed['due']));
        $this->onDay(MembershipTermDays::after($renewed['due'], 10));

        $toPlan = $this->planOf(PlanTerm::Monthly, 4000);
        $changed = $this->app->make(MembershipPlanChanges::class)->change($renewed['membership'], $toPlan, null, MembershipTermDays::after($renewed['due'], 10), null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $renewed['membership'], $toPlan, null), ActedBy::person($renewed['payer']), false, true);

        $this->assertInstanceOf(MembershipPlanChange::class, $changed);
        $credited = $this->figuresOf($renewed['line'])->credited;
        $this->assertGreaterThan(0, $credited);
        $this->assertLessThan(1500, $credited, 'Only the unused days of what is left.');
        $this->assertSame(1000 + $credited + $this->figuresOf($renewed['line'])->standing(), 2500, 'The void, the credit line and what still stands add up to the charge, each once.');
    }

    public function test_a_part_void_then_a_refund_of_the_rest_gives_the_term_back_whole(): void
    {
        $renewed = $this->renewed();
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($renewed['invoice'], $renewed['line'], LedgerAdjustmentType::Void, 1000, 'A part taken back.', ActedBy::system()));
        $this->refund($renewed, 1500);

        $this->assertSame($renewed['before'], $this->paidThrough($renewed['membership']));
        $this->assertSame([RenewalHoldReason::TermVoided], $this->app->make(RenewalHolds::class)->heldFor($renewed['membership'], $renewed['due']));
        $figures = $this->figuresOf($renewed['line']);
        $this->assertSame([1000, 1500, 0], [$this->givenBackAsCredit($renewed['line']), $figures->refunded, $figures->standing()], 'Each part once, adding up to the charge.');
    }

    public function test_a_part_refund_then_a_void_of_the_whole_gives_the_term_back_whole(): void
    {
        $renewed = $this->renewed();
        $this->refund($renewed, 1000);
        $this->assertSame($renewed['through'], $this->paidThrough($renewed['membership']), 'A part refund leaves the span.');

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($renewed['invoice'], $renewed['line'], LedgerAdjustmentType::Void, 2500, 'The rest taken back.', ActedBy::system()));

        $this->assertSame($renewed['before'], $this->paidThrough($renewed['membership']));
        $this->assertSame([RenewalHoldReason::TermVoided], $this->app->make(RenewalHolds::class)->heldFor($renewed['membership'], $renewed['due']));
        $figures = $this->figuresOf($renewed['line']);
        $this->assertSame([1500, 1000, 0], [$this->givenBackAsCredit($renewed['line']), $figures->refunded, $figures->standing()], 'Each part once, adding up to the charge.');
    }

    public function test_a_void_after_a_refund_of_the_same_money_takes_nothing_more_off_what_the_line_stands_at(): void
    {
        $renewed = $this->renewed();
        $this->refund($renewed, 1000);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($renewed['invoice'], $renewed['line'], LedgerAdjustmentType::Void, 1000, 'The refunded part taken back.', ActedBy::system()));

        $figures = $this->figuresOf($renewed['line']);
        $this->assertSame(0, $this->givenBackAsCredit($renewed['line']), 'The void gives nothing back: the refund gave it.');
        $this->assertSame(1500, $figures->standing(), 'The line stands at what is still kept, each amount taken off once.');
        $this->assertSame(1500, $this->app->make(RefundOrders::class)->refundable($renewed['payment']));
        $this->assertSame($renewed['through'], $this->paidThrough($renewed['membership']), 'Money is still kept, so the term stays paid.');
    }

    /**
     * A member whose first term was paid and whose renewal a saved card paid on its due day, the clock on
     * that day.
     *
     * @return array{payer: Person, membership: Membership, due: string, before: string, through: string, invoice: Invoice, line: InvoiceLine, payment: Payment}
     */
    private function renewed(): array
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->runHour();
        [$invoice] = $this->renewals($payer);
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame(PaymentsChargeState::Succeeded, $charge->state);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();

        return [
            'payer' => $payer,
            'membership' => $membership,
            'due' => $due,
            'before' => MembershipTermDays::lastOf($billingDay, $today),
            'through' => (string) $line->term_ends_on,
            'invoice' => $invoice,
            'line' => $line,
            'payment' => $this->stored(Payment::class)->where('reference', $charge->public_id)->sole(),
        ];
    }

    /**
     * Refund part of the renewal's payment through the plugin, the day left where it is, and work it.
     *
     * @param  array{payment: Payment}  $renewed  The renewal.
     * @param  int  $amount  How much, in minor units.
     */
    private function refund(array $renewed, int $amount): void
    {
        [$admin] = $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle]);
        $orders = $this->app->make(RefundOrders::class);
        $order = $orders->order($renewed['payment'], new Money($amount, self::CURRENCY), null, 'A part given back.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($order, ActedBy::person($admin)));
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
    }

    /**
     * The paid-through day of a membership as standing reads it.
     *
     * @param  Membership  $membership  The membership.
     */
    private function paidThrough(Membership $membership): ?string
    {
        return $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
    }

    /**
     * What voids of a line gave back as credit.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function givenBackAsCredit(InvoiceLine $line): int
    {
        return (int) $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sum('amount');
    }

    /**
     * What a line comes to now.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function figuresOf(InvoiceLine $line): LineFigures
    {
        return $this->app->make(LedgerReader::class)->figures([$line->id])[$line->id];
    }
}
