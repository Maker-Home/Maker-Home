<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\RefundLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Pricing\TaxTable;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChangePreview;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Tests\ApiTestCase;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * A charged line is given back once (docs/design.md PAY-42, PAY-16, PAY-69, R645, P6, P7): the credit line of a
 * change of plan names the line it gives back part of, and what that line still stands at takes it off, so a
 * void, a refund recorded, a refund ordered or confirmed and a later line each give back no more than is left.
 * After a move down made now, refunded to the card or left as credit, and after a move up, a void of the whole
 * term's line and a refund of the whole payment are refused, and the rest is what may go back. A second change
 * in a term is worked from the first change's charge line, a failed change gives back nothing, a charge line
 * voided gives back its own money, and a taxed term part refunded, then changed, returns each tax to the cent.
 */
final class PlanChangeGivesBackOnceTest extends BillingTestCase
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

    public function test_after_a_move_down_refunded_one_left_as_credit_and_a_move_up_the_term_s_line_gives_back_only_the_rest(): void
    {
        $ways = [
            'a move down refunded to the card' => fn (): array => $this->movedDownNow('succeeded'),
            'a move down whose refund failed, left as credit' => fn (): array => $this->movedDownNow('neverWorks'),
            'a move up' => fn (): array => $this->movedUp(),
        ];
        foreach ($ways as $way => $changed) {
            $term = $changed();
            $line = $term['line'];
            $invoice = $this->stored(Invoice::class)->whereKey($line->invoice_id)->sole();
            $figures = $this->figuresOf($line);
            $credited = $this->creditLineOf($term['change'])['total'];
            $this->assertSame([$credited, 2500 - $credited], [$figures->credited, $figures->standing()], "The credit line takes its days off the term's line, for {$way}.");
            $this->assertSame($line->id, $this->creditLineOf($term['change'])['line']->gives_back_of_line_id, "The credit line names the line it gives back part of, for {$way}.");
            $this->assertSame([0, true], [$figures->refunded, $figures->paidInFull], "What is owed and paid in full do not change, for {$way}.");

            $whole = $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500, 'The whole term.', ActedBy::system());
            $this->assertInstanceOf(Refusal::class, $whole);
            $this->assertSame([RefusalCode::NothingOwed, ['amount' => 'At most '.(2500 - $credited).'.']], ApiTestCase::withoutTags([$whole->code, $whole->fields]), "A void of the whole term's line is refused with what is left, for {$way}.");
            $this->assertStringContainsString('a later line gave back', $whole->message);
            $orders = $this->app->make(RefundOrders::class);
            $order = $orders->order($term['payment'], new Money(2500, self::CURRENCY), null, 'The whole term.', ActedBy::person($term['admin']));
            $this->assertInstanceOf(Refusal::class, $order);
            $this->assertSame(RefusalCode::RefundTooLarge, $order->code, "An ordered refund of the whole payment is refused, for {$way}.");
            $recorded = $this->ledger()->refund(new NewRefund($term['payment'], 'whole-'.$term['payment']->public_id, 'The whole term.', [new RefundPart($line, 2500)], $term['admin']));
            $this->assertInstanceOf(Refusal::class, $recorded);
            $this->assertSame(RefusalCode::RefundTooLarge, $recorded->code, "A refund recorded of the whole line is refused, for {$way}.");
            $this->assertSame(2500 - $credited, $orders->refundable($term['payment']), "What may be refunded is the rest, for {$way}.");
            [, $as] = $this->signedIn([Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
            $this->callOperation('GET', '/api/v1/payments/'.$term['payment']->public_id, null, $as)->assertStatus(200)->assertJsonPath('refundable.amount', 2500 - $credited);

            $rest = $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500 - $credited, 'The rest.', ActedBy::system());
            $this->assertInstanceOf(InvoiceAdjustment::class, $rest, "A void of the rest is taken, for {$way}.");
            $this->assertSame(2500 - $credited, (int) $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sum('amount'), "The void credits the rest and no more, for {$way}.");
            $this->assertSame(0, $this->figuresOf($line)->standing());
            $this->assertSame(0, $orders->refundable($term['payment']), "Nothing is left to refund, for {$way}.");
        }
    }

    public function test_a_void_while_the_change_s_refund_is_under_way_is_held_to_the_rest(): void
    {
        $term = $this->movedDownNow('pending');
        $order = $this->stored(RefundOrder::class)->whereKey($term['change']->refund_order_id)->sole();
        $this->assertSame(PaymentReportsRefundState::Pending, $order->state);
        $line = $term['line'];
        $invoice = $this->stored(Invoice::class)->whereKey($line->invoice_id)->sole();
        $credited = $this->creditLineOf($term['change'])['total'];

        $whole = $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500, 'The whole term.', ActedBy::system());
        $this->assertInstanceOf(Refusal::class, $whole);
        $this->assertSame(RefusalCode::NothingOwed, $whole->code);
        $more = $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500 - $credited + 1, 'A cent more.', ActedBy::system());
        $this->assertInstanceOf(Refusal::class, $more);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500 - $credited, 'The rest.', ActedBy::system()));
        $this->assertSame(2500 - $credited, (int) $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sum('amount'));
    }

    public function test_a_second_change_in_a_term_is_worked_from_the_first_change_s_charge_line_and_never_credits_the_term_again(): void
    {
        $up = $this->movedUp();
        $first = $this->creditLineOf($up['change']);
        $chargeLine = $this->chargeLineOf($up['change']);
        $termBefore = $this->figuresOf($up['line']);
        $this->onDay(MembershipTermDays::after($up['today'], 5));
        $down = $this->planOf(PlanTerm::Monthly, 1000);
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($up['membership'], $down, true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);

        $second = $changes->change($up['membership'], $down, PlanChangeTimeframe::Now, $this->app->make(MembershipDays::class)->today(), new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $up['membership'], $down, PlanChangeTimeframe::Now), ActedBy::person($up['admin']), true, true);

        $this->assertInstanceOf(MembershipPlanChange::class, $second);
        $this->assertSame(PlanChangeState::Applied, $second->state);
        $credit = $this->creditLineOf($second);
        $this->assertSame($chargeLine->id, $credit['line']->gives_back_of_line_id, 'The second change gives back part of the first change\'s charge line.');
        $charge = $this->figuresOf($chargeLine);
        $this->assertSame($credit['total'], $charge->credited);
        $this->assertGreaterThanOrEqual(0, $charge->standing(), 'No more than the charge line stands at.');
        $this->assertLessThan($chargeLine->amount, $credit['total'], 'Only the unused days of the charge line.');
        $this->assertSame([$termBefore->credited, $termBefore->standing()], [$this->figuresOf($up['line'])->credited, $this->figuresOf($up['line'])->standing()], 'The term\'s line is not credited again.');
        $this->assertSame($first['total'], $this->figuresOf($up['line'])->credited);
        $this->assertSame($down->id, $this->app->make(MembershipPlans::class)->now($up['membership'])->id);
        if ($second->refund_order_id !== null) {
            $order = $this->stored(RefundOrder::class)->whereKey($second->refund_order_id)->sole();
            $this->assertContains($order->payment_id, [$up['payment']->id, $up['changePayment']->id], 'The refund goes back through a payment that paid the line or the line it gives back part of.');
            $this->assertLessThanOrEqual($credit['total'], $order->amount);
        }
    }

    public function test_a_second_move_down_goes_back_through_the_term_s_payment_where_the_first_change_s_charge_line_was_paid_from_its_credit(): void
    {
        $term = $this->movedDownNow('succeeded');
        $firstOrder = $this->stored(RefundOrder::class)->whereKey($term['change']->refund_order_id)->sole();
        $chargeLine = $this->chargeLineOf($term['change']);
        $this->onDay(MembershipTermDays::after($term['today'], 3));
        $lower = $this->planOf(PlanTerm::Monthly, 500);
        $changes = $this->app->make(MembershipPlanChanges::class);

        $preview = $changes->preview($term['membership'], $lower, true, true);

        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertNotNull($preview->refundFrom, 'The charge line was paid from the term\'s credit, so its payment is the term\'s.');
        $this->assertSame($term['payment']->id, $preview->refundFrom->id);
        $second = $changes->change($term['membership'], $lower, PlanChangeTimeframe::Now, $this->app->make(MembershipDays::class)->today(), new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $term['membership'], $lower, PlanChangeTimeframe::Now), ActedBy::person($term['admin']), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $second);
        $this->assertSame($chargeLine->id, $this->creditLineOf($second)['line']->gives_back_of_line_id);
        $orders = $this->app->make(RefundOrders::class);
        $this->assertGreaterThanOrEqual(0, $orders->stillHolds($term['payment']));
        $this->assertLessThanOrEqual(2500, $firstOrder->amount + $this->stored(RefundOrder::class)->whereKey($second->refund_order_id)->sole()->amount + ($this->figuresOf($term['line'])->standing()), 'The two refunds and what the term\'s line still stands at add up to no more than it charged.');
    }

    public function test_a_failed_change_gives_back_nothing_of_the_term_s_line(): void
    {
        $start = $this->billingToday();
        $payer = $this->payer('neverWorks');
        [$membership, , , $invoice] = $this->firstTermInvoice($payer, $start, 1500);
        $payment = $this->ledgerRows->pay($invoice);
        $term = $this->onTenthDay($payer, $membership, $this->planOf(PlanTerm::Monthly, 2500), $this->planOf(PlanTerm::Monthly, 4000), $start, MembershipTermDays::lastOf(new BillingDay($start), $start), $invoice, $payment);

        $change = $this->app->make(MembershipPlanChanges::class)->change($membership, $term['to'], null, $term['today'], null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $membership, $term['to'], null), ActedBy::person($payer), false, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $this->assertGreaterThan(0, $this->figuresOf($term['line'])->credited, 'While the charge is under way the credit line stands.');
        $this->work();

        $this->assertSame(PlanChangeState::Failed, $this->stored(MembershipPlanChange::class)->whereKey($change->id)->sole()->state);
        $this->assertTrue($this->figuresOf($this->creditLineOf($change)['line'])->void);
        $figures = $this->figuresOf($term['line']);
        $this->assertSame([0, 2500], [$figures->credited, $figures->standing()], 'A credit line voided gives back nothing.');
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $term['line'], LedgerAdjustmentType::Void, 2500, 'The whole term.', ActedBy::system()));
    }

    public function test_a_change_s_charge_line_voided_gives_back_its_own_money_and_the_term_s_line_stays_reduced(): void
    {
        $up = $this->movedUp();
        $chargeLine = $this->chargeLineOf($up['change']);
        $chargeInvoice = $this->stored(Invoice::class)->whereKey($chargeLine->invoice_id)->sole();
        $before = $this->figuresOf($up['line']);

        $voided = $this->ledger()->adjust($chargeInvoice, $chargeLine, LedgerAdjustmentType::Void, $chargeLine->amount, 'The new plan taken back.', ActedBy::system());

        $this->assertInstanceOf(InvoiceAdjustment::class, $voided);
        $this->assertSame($chargeLine->amount, (int) $this->stored(Credit::class)->where('given_back_of_line_id', $chargeLine->id)->sum('amount'), 'The charge line gives back what paid it.');
        $after = $this->figuresOf($up['line']);
        $this->assertSame([$before->credited, $before->standing()], [$after->credited, $after->standing()], 'The term\'s line stays reduced by the credit line.');
        $this->assertGreaterThan(0, $after->credited);
    }

    public function test_a_change_made_now_waits_while_a_refund_of_the_present_term_is_under_way_for_a_move_up_as_well(): void
    {
        $term = $this->paidThroughPlugin('pending');
        $admin = $this->people->person();
        $orders = $this->app->make(RefundOrders::class);
        $part = $orders->order($term['payment'], new Money(100, self::CURRENCY), null, 'A part given back.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $part);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($part, ActedBy::person($admin)));

        $toPlan = $this->planOf(PlanTerm::Monthly, 4000);
        $up = $this->app->make(MembershipPlanChanges::class)->change($term['membership'], $toPlan, null, $term['today'], null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $term['membership'], $toPlan, null), ActedBy::person($term['payer']), false, true);

        $this->assertInstanceOf(Refusal::class, $up);
        $this->assertSame(RefusalCode::RefundUnderWay, $up->code);
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count());
    }

    public function test_a_line_that_gives_back_more_than_its_charge_still_stands_at_is_refused_by_the_ledger(): void
    {
        $term = $this->paidThroughPlugin();
        $item = static fn (int $amount): PricedLine => new PricedLine(new DueItem(InvoiceLineType::PlanChangeCredit, $term['membership']->public_id, 'Unused days', new Money(-$amount, self::CURRENCY), null, null, [], null, $term['line']->public_id));
        $charge = new PricedLine(new DueItem(InvoiceLineType::PlanChangeCharge, $term['membership']->public_id, 'New plan', new Money(100, self::CURRENCY)));

        $over = $this->ledger()->raise(new NewInvoice($term['payer'], LedgerInvoiceType::PlanChange, [$item(2501), $charge], $term['today']));
        $this->assertInstanceOf(Refusal::class, $over);
        $this->assertSame(RefusalCode::RefundTooLarge, $over->code);
        $this->assertSame(0, $this->figuresOf($term['line'])->credited, 'Nothing is written.');

        $whole = $this->ledger()->raise(new NewInvoice($term['payer'], LedgerInvoiceType::PlanChange, [$item(2500), $charge], $term['today']));
        $this->assertInstanceOf(Invoice::class, $whole);
        $this->assertSame([2500, 0], [$this->figuresOf($term['line'])->credited, $this->figuresOf($term['line'])->standing()]);
        $again = $this->ledger()->raise(new NewInvoice($term['payer'], LedgerInvoiceType::PlanChange, [$item(1), $charge], $term['today']));
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::RefundTooLarge, $again->code, 'Two lines never give back more than one charged.');
    }

    public function test_a_taxed_term_part_refunded_then_changed_gives_back_no_more_than_it_stands_at_and_returns_its_tax_to_the_cent(): void
    {
        $this->app->forgetInstance(PriceQuotes::class);
        $this->app->forgetInstance(MembershipPlanChanges::class);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::PlanChangeCharge, null, null));
        foreach (['on the term\'s first day' => 0, 'ten days in' => 10] as $when => $daysIn) {
            $start = $this->billingToday();
            $payer = $this->payer(null);
            $this->savedFake($payer, $this->plugin);
            [$membership, , $to, $invoice] = $this->firstTermInvoice($payer, $start, 1500, [new LineTax('Sales tax', 70000, new Money(175, self::CURRENCY))]);
            $charge = $this->payments->charge($invoice);
            $this->company->refundsEnd[$charge->public_id] = 'succeeded';
            $this->work();
            $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
            $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
            $admin = $this->people->person();
            $orders = $this->app->make(RefundOrders::class);
            $part = $orders->order($payment, new Money(1000, self::CURRENCY), null, 'A part given back.', ActedBy::person($admin));
            $this->assertInstanceOf(RefundOrder::class, $part);
            $this->assertInstanceOf(RefundOrder::class, $orders->confirm($part, ActedBy::person($admin)));
            $this->work();
            $standing = $this->figuresOf($line)->standing();
            $this->assertSame(1675, $standing);
            $this->onDay(MembershipTermDays::after($start, $daysIn));

            $changes = $this->app->make(MembershipPlanChanges::class);
            $preview = $changes->preview($membership, $to, true, true);
            $this->assertInstanceOf(PlanChangePreview::class, $preview);
            $change = $changes->change($membership, $to, PlanChangeTimeframe::Now, $this->app->make(MembershipDays::class)->today(), new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $membership, $to, PlanChangeTimeframe::Now), ActedBy::person($admin), true, true);

            $this->assertInstanceOf(MembershipPlanChange::class, $change, "The change is made {$when}.");
            $credit = $this->creditLineOf($change);
            $this->assertLessThanOrEqual($standing, $credit['total'], "The credit with its tax never passes what the line stands at, {$when}.");
            $rest = $this->figuresOf($line)->standing();
            $this->assertSame($standing - $credit['total'], $rest);
            if ($daysIn === 0) {
                $this->assertLessThanOrEqual(1, $rest, 'On the term\'s first day the credit is all the line stands at, but for the cent of rounding.');
            } else {
                $this->assertGreaterThan(100, $rest);
            }
            if ($rest > 0) {
                $this->assertNotInstanceOf(Refusal::class, $this->ledger()->refund(new NewRefund($payment, 'rest-'.$payment->public_id, 'The rest.', [new RefundPart($line, $rest)], $admin)));
            }
            $returned = (int) $this->stored(RefundLine::class)->where('invoice_line_id', $line->id)->whereNotNull('invoice_line_tax_id')->sum('amount')
                - (int) $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $credit['line']->id)->sum('amount');
            $this->assertSame(175, $returned, "The refunds and the credit line together return the tax charged, to the cent, {$when}.");
            $this->assertSame(0, $this->figuresOf($line)->standing());
        }
    }

    /**
     * A member like {@see paidThroughPlugin()}'s, moved down now by an admin, the refund to the card ending as a
     * word says and worked.
     *
     * @param  string  $refunds  How the refund ends at the company.
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment, change: MembershipPlanChange, admin: Person}
     */
    private function movedDownNow(string $refunds): array
    {
        $term = $this->paidThroughPlugin($refunds);
        $admin = $this->people->person();
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($term['membership'], $term['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertGreaterThan(0, $preview->refundAmount);
        $change = $changes->change($term['membership'], $term['to'], PlanChangeTimeframe::Now, $term['today'], new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $term['membership'], $term['to'], PlanChangeTimeframe::Now), ActedBy::person($admin), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $this->work();

        return [...$term, 'change' => $change, 'admin' => $admin];
    }

    /**
     * A member like {@see paidThroughPlugin()}'s, moved up by the payer to a plan of 40.00, the charge paid.
     *
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, line: InvoiceLine, payment: Payment, change: MembershipPlanChange, admin: Person, changePayment: Payment}
     */
    private function movedUp(): array
    {
        $term = $this->paidThroughPlugin();
        $dearer = $this->planOf(PlanTerm::Monthly, 4000);
        $change = $this->app->make(MembershipPlanChanges::class)->change($term['membership'], $dearer, null, $term['today'], null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $term['membership'], $dearer, null), ActedBy::person($term['payer']), false, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $this->work();
        $stored = $this->stored(MembershipPlanChange::class)->whereKey($change->id)->sole();
        $this->assertSame(PlanChangeState::Applied, $stored->state);
        $charge = $this->stored(Charge::class)->whereKey($stored->charge_id)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $charge->state);

        return [...$term, 'to' => $dearer, 'change' => $stored, 'admin' => $this->people->person(), 'changePayment' => $this->stored(Payment::class)->where('reference', $charge->public_id)->sole()];
    }

    /**
     * The credit line of a change's invoice, with what it gives back, tax included.
     *
     * @param  MembershipPlanChange  $change  The change.
     * @return array{line: InvoiceLine, total: int}
     */
    private function creditLineOf(MembershipPlanChange $change): array
    {
        $invoiceKey = $this->stored(MembershipPlanChange::class)->whereKey($change->id)->value('invoice_id');
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoiceKey)->where('type', InvoiceLineType::PlanChangeCredit->value)->sole();

        return ['line' => $line, 'total' => -$this->figuresOf($line)->total];
    }

    /**
     * The charge line of a change's invoice.
     *
     * @param  MembershipPlanChange  $change  The change.
     */
    private function chargeLineOf(MembershipPlanChange $change): InvoiceLine
    {
        $invoiceKey = $this->stored(MembershipPlanChange::class)->whereKey($change->id)->value('invoice_id');

        return $this->stored(InvoiceLine::class)->where('invoice_id', $invoiceKey)->where('type', InvoiceLineType::PlanChangeCharge->value)->sole();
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
