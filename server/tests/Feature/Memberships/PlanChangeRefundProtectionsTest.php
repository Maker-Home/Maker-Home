<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanChangeRefundTo;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\RefundOrders;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChangePreview;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * The protections of the refund of a move down made now, each with a test that would miss it (docs/design.md
 * PAY-41, PAY-10, PAY-16, R645): an ordinary refund ordered before the change and confirmed after is held to
 * what the payment still holds; the refund goes back only through a payment of the present payer, and a
 * household's former payer's is not one; a refund that pays out a credit takes no more than is left of it,
 * when ordered and when confirmed; the guards of an order that names a credit; a dispute lost, and a term paid
 * in cash and by card; and money settled by hand as given back after its credit was spent is logged at error.
 */
final class PlanChangeRefundProtectionsTest extends BillingTestCase
{
    use TermsPaidThroughAPlugin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::PlanChangeCharge, fn (): PlanChangePaidLines => $this->app->make(PlanChangePaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::MembershipChange, function (Charge $charge): void {
            $this->app->make(MembershipPlanChanges::class)->chargeEnded($charge);
        });
    }

    public function test_an_ordinary_refund_ordered_before_the_change_and_confirmed_after_is_held_to_what_the_payment_still_holds(): void
    {
        $split = $this->paidThroughPlugin(fromCredit: 2000);
        $admin = $this->people->person();
        $orders = $this->app->make(RefundOrders::class);
        $ordinary = $orders->order($split['payment'], new Money(500, self::CURRENCY), null, 'The card\'s part.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $ordinary, 'Ordered, and not yet confirmed: it holds nothing.');

        $change = $this->moveDown($split, $admin);
        $this->assertNotNull($change->refund_order_id);
        $this->assertSame(500, $this->stored(RefundOrder::class)->whereKey($change->refund_order_id)->sole()->amount, 'The change refunds the card\'s whole part.');
        $this->assertSame(500, $orders->leftOf($split['payment'])[$split['line']->id], 'The line still has the card\'s part to give back.');
        $confirmed = $orders->confirm($ordinary, ActedBy::person($admin));

        $this->assertInstanceOf(Refusal::class, $confirmed);
        $this->assertSame(RefusalCode::RefundTooLarge, $confirmed->code, 'The payment holds nothing more: the change\'s refund took it.');
        $this->assertSame(0, $orders->stillHolds($split['payment']));
    }

    public function test_the_refund_goes_back_only_through_a_payment_of_the_present_payer_and_never_a_former_payer_s(): void
    {
        $household = $this->householdTermPaidByFormerPayer();
        $changes = $this->app->make(MembershipPlanChanges::class);

        $preview = $changes->preview($household['membership'], $household['to'], true, true);

        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertSame([PlanChangeRefundTo::Credit, 0, null], [$preview->refundTo, $preview->refundAmount, $preview->refundFrom], 'The former payer\'s card is not the present payer\'s to be refunded to.');
        $this->assertNotSame($household['payer']->id, $household['payment']->payer_person_id);
        $own = $this->paidThroughPlugin();
        $ownPreview = $changes->preview($own['membership'], $own['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $ownPreview);
        $this->assertSame([PlanChangeRefundTo::PaymentMethod, $own['payment']->id], [$ownPreview->refundTo, $ownPreview->refundFrom?->id], 'The present payer\'s own card is.');
    }

    public function test_a_refund_that_pays_out_a_credit_takes_no_more_than_is_left_of_it_when_ordered_and_when_confirmed(): void
    {
        $term = $this->paidThroughPlugin('neverWorks');
        $admin = $this->people->person();
        $change = $this->moveDown($term, $admin);
        $this->work();
        $credit = $this->changeCreditOf($change);
        $orders = $this->app->make(RefundOrders::class);

        $over = $orders->order($term['payment'], new Money($credit->amount + 1, self::CURRENCY), null, 'More than the credit.', ActedBy::person($admin), false, $credit);
        $this->assertInstanceOf(Refusal::class, $over);
        $this->assertSame(RefusalCode::RefundTooLarge, $over->code, 'Ordered: no more than is left of the credit, though the payment holds more.');
        $this->assertGreaterThan($credit->amount + 1, $orders->stillHolds($term['payment']));

        $whole = $orders->order($term['payment'], new Money($credit->amount, self::CURRENCY), null, 'The credit.', ActedBy::person($admin), false, $credit);
        $this->assertInstanceOf(RefundOrder::class, $whole);
        $invoice = $this->ledgerRows->invoice($term['payer'], [100]);
        $this->assertSame(100, $this->ledger()->spendCredit($invoice), 'An order not yet confirmed holds nothing, so the credit is spent.');
        $confirmed = $orders->confirm($whole, ActedBy::person($admin));

        $this->assertInstanceOf(Refusal::class, $confirmed);
        $this->assertSame(RefusalCode::RefundTooLarge, $confirmed->code, 'Confirmed: no more than is left of the credit now.');
    }

    public function test_an_order_that_names_a_credit_names_no_line_moves_no_paid_through_day_and_pays_out_its_own_payer_s(): void
    {
        $term = $this->paidThroughPlugin('neverWorks');
        $admin = $this->people->person();
        $credit = $this->changeCreditOf($this->moveDown($term, $admin));
        $other = $this->paidThroughPlugin();
        $orders = $this->app->make(RefundOrders::class);
        $before = $this->stored(RefundOrder::class)->where('credit_id', $credit->id)->count();
        $guards = [
            'with lines' => fn (): mixed => $orders->order($term['payment'], new Money(100, self::CURRENCY), [['lineId' => $term['line']->public_id, 'amount' => 100]], 'Lines.', ActedBy::person($admin), false, $credit),
            'moving the paid-through day back' => fn (): mixed => $orders->order($term['payment'], new Money(100, self::CURRENCY), null, 'The day.', ActedBy::person($admin), true, $credit),
            'of another payer' => fn (): mixed => $orders->order($other['payment'], new Money(100, self::CURRENCY), null, 'Another payer.', ActedBy::person($admin), false, $credit),
            'recorded as made for another payer' => fn (): mixed => $this->ledger()->refundAsMade($other['payment'], 'guard-'.$other['payment']->public_id, 'Another payer.', 100, by: ActedBy::system(), credit: $credit),
        ];
        foreach ($guards as $way => $call) {
            try {
                $call();
                $this->fail("An order naming a credit {$way} is a fault.");
            } catch (\LogicException $fault) {
                $this->assertNotSame('', $fault->getMessage());
            }
        }
        $this->assertSame($before, $this->stored(RefundOrder::class)->where('credit_id', $credit->id)->count(), 'Nothing is ordered.');
    }

    public function test_a_dispute_lost_leaves_it_all_as_credit_and_a_term_paid_in_cash_and_by_card_refunds_through_the_card_up_to_its_part(): void
    {
        $disputed = $this->paidThroughPlugin();
        $charge = $this->stored(Charge::class)->where('public_id', $disputed['payment']->reference)->sole();
        $reference = (string) $charge->provider_reference;
        $report = new PaymentReport(PaymentReportType::Dispute, 'fake-dp-'.$reference, new \DateTimeImmutable('-1 hour'), chargeProviderReference: $reference, amount: new Money(100, self::CURRENCY), disputeStatus: PaymentDisputeState::Lost);
        DB::transaction(function () use ($report): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, $report);
        });
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($disputed['membership'], $disputed['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertSame([PlanChangeRefundTo::Credit, 0], [$preview->refundTo, $preview->refundAmount], 'A dispute lost of part of it: nothing more goes back to the card.');

        $two = $this->paidThroughPlugin(fromCash: 2000);
        $preview = $changes->preview($two['membership'], $two['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertSame([PlanChangeRefundTo::PaymentMethod, $two['payment']->id, 500], [$preview->refundTo, $preview->refundFrom?->id, $preview->refundAmount], 'The card payment, the newest, up to what it paid of the line; the cash is not refunded here.');
        $this->assertGreaterThan(500, -$preview->lines[0]->total()->amount - $preview->lines[1]->total()->amount);
    }

    public function test_money_settled_as_given_back_after_the_credit_it_paid_out_was_spent_is_logged_at_error(): void
    {
        $term = $this->paidThroughPlugin('neverWorks');
        $admin = $this->people->person();
        $credit = $this->changeCreditOf($this->moveDown($term, $admin));
        $this->work();
        $invoice = $this->ledgerRows->invoice($term['payer'], [$credit->amount]);
        $this->assertSame($credit->amount, $this->ledger()->spendCredit($invoice));
        $log = $this->recordedLog();
        $this->app->forgetInstance(Ledger::class);

        $refund = $this->app->make(Ledger::class)->refundAsMade($term['payment'], 'by-hand-'.$term['payment']->public_id, 'Settled by hand as given back.', $credit->amount, by: ActedBy::person($admin), credit: $credit);

        $this->assertInstanceOf(Refund::class, $refund);
        $this->assertTrue($log->has('error', 'Money went back that pays out a credit, and less of the credit was left than went back: the rest is taken from the payment\'s lines and credit'));
        $this->assertSame($credit->amount, (int) $this->stored(RefundLine::class)->where('refund_id', $refund->id)->where('invoice_line_id', $term['line']->id)->sum('amount'), 'The rest is given back of the term\'s line, which still stands at it.');
    }

    /**
     * An admin moves a term's membership down now with the refund the preview shows.
     *
     * @param  array{membership: Membership, to: Plan, today: string}  $term  The term.
     * @param  Person  $admin  The admin.
     */
    private function moveDown(array $term, Person $admin): MembershipPlanChange
    {
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($term['membership'], $term['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $change = $changes->change($term['membership'], $term['to'], PlanChangeTimeframe::Now, $term['today'], new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $term['membership'], $term['to'], PlanChangeTimeframe::Now), ActedBy::person($admin), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);

        return $change;
    }

    /**
     * The credit a change's invoice left.
     *
     * @param  MembershipPlanChange  $change  The change.
     */
    private function changeCreditOf(MembershipPlanChange $change): Credit
    {
        $invoice = $this->stored(Invoice::class)->whereKey($change->invoice_id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->where('type', InvoiceLineType::PlanChangeCredit->value)->sole();

        return $this->stored(Credit::class)->where('from_line_id', $line->id)->sole();
    }
}
