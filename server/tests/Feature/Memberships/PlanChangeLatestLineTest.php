<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\Disputes;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Pricing\TaxTable;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\PlanChangePreview;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * A change of plan gives back only out of the latest line that holds today (docs/design.md PAY-42, PAY-16,
 * PAY-69, R645): where that line is void, stands at nothing, or there is none, the change credits nothing and
 * names nothing, and still goes through. A void of a line a later line gave back part of takes no more than
 * the line charges less that part, so an amount waived is never given back. A credit that takes all the line
 * stands at returns its tax to the cent. After a move down, a refund the payment company reports, a dispute
 * lost and a refund recorded by hand give the line only the rest, and keep what is left as not applied. The
 * payer's own read of a payment does not say what may be refunded.
 */
final class PlanChangeLatestLineTest extends BillingTestCase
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

    public function test_a_second_change_after_the_first_change_s_charge_line_was_voided_whole_credits_nothing_and_goes_through(): void
    {
        $up = $this->movedUp();
        $chargeLine = $this->chargeLineOf($up['change']);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($this->stored(Invoice::class)->whereKey($chargeLine->invoice_id)->sole(), $chargeLine, LedgerAdjustmentType::Void, $chargeLine->amount, 'The new plan taken back.', ActedBy::system()));
        $termBefore = $this->figuresOf($up['line']);
        $this->onDay(MembershipTermDays::after($up['today'], 5));
        $dearer = $this->planOf(PlanTerm::Monthly, 5000);

        $second = $this->app->make(MembershipPlanChanges::class)->change($up['membership'], $dearer, null, $this->app->make(MembershipDays::class)->today(), null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $up['membership'], $dearer, null), ActedBy::person($up['payer']), false, true);

        $this->assertInstanceOf(MembershipPlanChange::class, $second, 'The change goes through.');
        $credit = $this->creditLineOf($second);
        $this->assertSame([0, null], [$credit['total'], $credit['line']->gives_back_of_line_id], 'Nothing is credited, and no line is named.');
        $this->assertSame([$termBefore->credited, $termBefore->standing()], [$this->figuresOf($up['line'])->credited, $this->figuresOf($up['line'])->standing()], 'The term\'s line is not credited again.');
    }

    public function test_a_later_line_voided_whole_after_its_payment_never_lets_the_change_fall_back_to_an_earlier_line(): void
    {
        $start = $this->billingToday();
        $payer = $this->payer();
        $yearly = $this->planOf(PlanTerm::Yearly, 27000);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $yearly));
        $this->assertInstanceOf(Membership::class, $membership);
        $billingDay = new BillingDay($start);
        $year = $this->termInvoice($payer, $membership, 27000, $start, MembershipTermDays::lastOfYear($billingDay, $start));
        $month = $this->termInvoice($payer, $membership, 2500, $start, MembershipTermDays::lastOf($billingDay, $start));
        $monthLine = $this->stored(InvoiceLine::class)->where('invoice_id', $month->id)->sole();
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($month, $monthLine, LedgerAdjustmentType::Void, 2500, 'Raised by mistake.', ActedBy::system()));
        $this->onDay(MembershipTermDays::after($start, 10));

        $preview = $this->app->make(MembershipPlanChanges::class)->preview($membership, $this->planOf(PlanTerm::Yearly, 40000), true, true);

        $this->assertInstanceOf(PlanChangePreview::class, $preview, 'The year still holds today, so the change is offered.');
        $this->assertSame([0, null], [$preview->lines[0]->total()->amount, $preview->lines[0]->item->givesBackLineId], 'The latest line is void: nothing is credited, and the year\'s line is not named.');
        $this->assertSame(0, $this->figuresOf($this->stored(InvoiceLine::class)->where('invoice_id', $year->id)->sole())->credited);
    }

    public function test_a_term_paid_at_the_import_source_with_no_line_here_credits_nothing_and_the_change_goes_through(): void
    {
        $start = $this->billingToday();
        $payer = $this->payer();
        $from = $this->planOf(PlanTerm::Monthly, 2500);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $from));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->app->make(Memberships::class)->recordPeriod($membership, $start, MembershipTermDays::lastOf(new BillingDay($start), $start), MembershipWriter::Payment));
        $this->onDay(MembershipTermDays::after($start, 10));
        $today = $this->app->make(MembershipDays::class)->today();
        $dearer = $this->planOf(PlanTerm::Monthly, 4000);

        $preview = $this->app->make(MembershipPlanChanges::class)->preview($membership, $dearer, false, true);
        $change = $this->app->make(MembershipPlanChanges::class)->change($membership, $dearer, null, $today, null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $membership, $dearer, null), ActedBy::person($payer), false, true);

        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertSame([0, null], [$preview->lines[0]->total()->amount, $preview->lines[0]->item->givesBackLineId], 'No plan\'s price stands in for a line.');
        $this->assertInstanceOf(MembershipPlanChange::class, $change, 'The change goes through.');
        $this->work();
        $this->assertSame(PlanChangeState::Applied, $this->stored(MembershipPlanChange::class)->whereKey($change->id)->sole()->state);
        $this->assertSame(0, $this->creditLineOf($change)['total']);
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'Nothing is given back.');
    }

    public function test_a_void_of_a_waived_line_a_change_gave_back_part_of_returns_only_the_rest_of_what_was_paid(): void
    {
        $start = $this->billingToday();
        $payer = $this->payer(null);
        $this->savedFake($payer, $this->plugin);
        $from = $this->planOf(PlanTerm::Monthly, 5000);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $from));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(5000, self::CURRENCY), new LineTerm($start, MembershipTermDays::lastOf(new BillingDay($start), $start)))),
        ], $start));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Waive, 2000, 'A reduced first term.', ActedBy::system()));
        $this->payments->charge($invoice);
        $this->work();
        $this->assertTrue($this->figuresOf($line)->paidInFull);
        $this->onDay(MembershipTermDays::after($start, 14));
        $toPlan = $this->planOf(PlanTerm::Monthly, 8000);
        $change = $this->app->make(MembershipPlanChanges::class)->change($membership, $toPlan, null, $this->app->make(MembershipDays::class)->today(), null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $membership, $toPlan, null), ActedBy::person($payer), false, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $this->work();
        $credited = $this->figuresOf($line)->credited;
        $this->assertGreaterThan(0, $credited);

        $whole = $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 5000 - $credited, 'The rest of the price.', ActedBy::system());
        $most = $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 3000 - $credited, 'What is left of what was charged.', ActedBy::system());

        $this->assertInstanceOf(Refusal::class, $whole);
        $this->assertSame([RefusalCode::NothingOwed, ['amount' => 'At most '.(3000 - $credited).'.']], ApiTestCase::withoutTags([$whole->code, $whole->fields]), 'What was waived is not charged, so it is not voided.');
        $this->assertInstanceOf(InvoiceAdjustment::class, $most);
        $this->assertSame(3000 - $credited, (int) $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sum('amount'), 'The void gives back only the rest of what was paid.');
        $this->assertSame(0, $this->figuresOf($line)->standing());
    }

    public function test_a_credit_that_takes_all_the_line_stands_at_returns_its_price_and_its_tax_to_the_cent(): void
    {
        $this->app->forgetInstance(PriceQuotes::class);
        $this->app->forgetInstance(MembershipPlanChanges::class);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::PlanChangeCharge, null, null));
        $start = $this->billingToday();
        $payer = $this->payer(null);
        $this->savedFake($payer, $this->plugin);
        $from = $this->planOf(PlanTerm::Monthly, 3818);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $from));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(3818, self::CURRENCY), new LineTerm($start, MembershipTermDays::lastOf(new BillingDay($start), $start))), [], [new LineTax('Sales tax', 70000, new Money(267, self::CURRENCY))]),
        ], $start));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $charge = $this->payments->charge($invoice);
        $this->company->refundsEnd[$charge->public_id] = 'succeeded';
        $this->work();
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $admin = $this->people->person();
        $orders = $this->app->make(RefundOrders::class);
        $part = $orders->order($payment, new Money(2211, self::CURRENCY), null, 'A part given back.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $part);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($part, ActedBy::person($admin)));
        $this->work();
        $this->assertSame(145, (int) $this->stored(RefundLine::class)->where('invoice_line_id', $line->id)->whereNotNull('invoice_line_tax_id')->sum('amount'));
        $this->assertSame(1874, $this->figuresOf($line)->standing());

        $changes = $this->app->make(MembershipPlanChanges::class);
        $to = $this->planOf(PlanTerm::Monthly, 1500);
        $preview = $changes->preview($membership, $to, true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $change = $changes->change($membership, $to, PlanChangeTimeframe::Now, $this->app->make(MembershipDays::class)->today(), new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $membership, $to, PlanChangeTimeframe::Now), ActedBy::person($admin), true, true);

        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $credit = $this->creditLineOf($change)['line'];
        $creditTax = -(int) $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $credit->id)->sum('amount');
        $refundedTax = (int) $this->stored(RefundLine::class)->where('invoice_line_id', $line->id)->whereNotNull('invoice_line_tax_id')->sum('amount');
        $refundedPrice = (int) $this->stored(RefundLine::class)->where('invoice_line_id', $line->id)->whereNull('invoice_line_tax_id')->sum('amount');
        $this->assertSame([267, 3818], [$refundedTax + $creditTax, $refundedPrice - $credit->amount], 'The tax and the price both end where they were charged.');
        $this->assertSame(0, $this->figuresOf($line)->standing());
    }

    public function test_after_a_move_down_a_refund_the_company_reports_gives_the_line_only_the_rest_and_keeps_the_remainder_as_not_applied(): void
    {
        $term = $this->movedDownNow('succeeded');
        $rest = $this->figuresOf($term['line'])->standing();
        $this->assertGreaterThan(0, $rest);

        $refund = DB::transaction(fn (): Refund|Refusal => $this->ledger()->refundAsMade($term['payment'], 'company:'.$this->plugin->id->value.':fake-re-whole', 'Refunded at the payment company.', 2500, by: ActedBy::system()));

        $this->assertTheLineTookOnlyTheRest($term, $refund, $rest);
    }

    public function test_after_a_move_down_a_dispute_lost_gives_the_line_only_the_rest(): void
    {
        $term = $this->movedDownNow('succeeded');
        $rest = $this->figuresOf($term['line'])->standing();
        $charge = $this->stored(Charge::class)->where('public_id', $term['payment']->reference)->sole();

        $dispute = DB::transaction(fn (): Dispute => $this->app->make(Disputes::class)->record($this->plugin, $charge, 'fake-dp-'.$charge->public_id, PaymentDisputeState::Lost, new \DateTimeImmutable('-1 hour'), new Money(2500, self::CURRENCY)));

        $this->assertTheLineTookOnlyTheRest($term, $this->stored(Refund::class)->where('reference', 'dispute:'.$dispute->public_id)->sole(), $rest);
    }

    public function test_after_a_move_down_a_refund_recorded_by_hand_gives_the_line_only_the_rest(): void
    {
        $term = $this->movedDownNow('succeeded');
        $rest = $this->figuresOf($term['line'])->standing();

        $holds = $this->app->make(RefundOrders::class)->stillHolds($term['payment']);
        $this->assertGreaterThan($rest, $holds);

        $refund = $this->ledger()->recordOutsideRefund($term['payment'], new Money($holds, self::CURRENCY), $this->app->make(MembershipDays::class)->today(), 'Given back in cash.', null, ActedBy::person($term['admin']));

        $this->assertTheLineTookOnlyTheRest($term, $refund, $rest, $holds);
    }

    public function test_a_term_an_imported_payment_paid_moved_down_now_goes_back_through_the_source_s_plugin_and_its_line_gives_back_only_the_rest(): void
    {
        $source = $this->importSource();
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$source->name() => $this->plugin->id->value]);
        foreach ([RefundOrders::class, RefundWorker::class, MembershipPlanChanges::class] as $service) {
            $this->app->forgetInstance($service);
        }
        $start = $this->billingToday();
        $last = MembershipTermDays::lastOf(new BillingDay($start), $start);
        $payer = $this->payer(null);
        $this->savedFake($payer, $this->plugin);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $this->planOf(PlanTerm::Monthly, 2500)));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->app->make(Memberships::class)->recordPeriod($membership, $start, $last, MembershipWriter::Payment));
        $companyReference = $this->company->chargedElsewhere(2500, self::CURRENCY, CarbonImmutable::now());
        $sourceId = $this->unknownId()->value;
        $payment = $this->actors->actingAs(self::importActor(), fn (): Payment => DB::transaction(function () use ($payer, $membership, $start, $last, $source, $sourceId, $companyReference): Payment {
            $invoice = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::ByHand, [
                new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term brought from before', new Money(2500, self::CURRENCY), new LineTerm($start, $last))),
            ], $start, originKey: 'import:'.$source->id->value.':invoice:'.$sourceId));
            $this->assertInstanceOf(Invoice::class, $invoice);
            $payment = $this->ledger()->bringPayment(new NewPayment($payer, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Plugin, MoneyImport::paymentKey($source->id->value, $sourceId), $start, $this->linesOf($invoice)));
            $this->assertInstanceOf(Payment::class, $payment);
            $this->app->make(ImportedPaymentDetails::class)->keep($payment, $companyReference, null, []);

            return $payment;
        }));
        $line = $this->stored(InvoiceLine::class)->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->sole();
        $this->onDay(MembershipTermDays::after($start, 10));
        $admin = $this->people->person();
        $changes = $this->app->make(MembershipPlanChanges::class);
        $to = $this->planOf(PlanTerm::Monthly, 1500);

        $preview = $changes->preview($membership, $to, true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertSame($payment->id, $preview->refundFrom?->id, 'The imported payment goes back through the plugin the setting names.');
        $change = $changes->change($membership, $to, PlanChangeTimeframe::Now, $this->app->make(MembershipDays::class)->today(), new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $membership, $to, PlanChangeTimeframe::Now), ActedBy::person($admin), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $this->work();
        $this->work();

        $order = $this->stored(RefundOrder::class)->whereKey($change->refund_order_id)->sole();
        $this->assertSame([PaymentReportsRefundState::Succeeded, $this->plugin->recordId], [$order->state, $order->plugin_id]);
        $this->assertSame(2500 - $preview->refundAmount, $this->company->leftOf($this->company->madeElsewhere[$companyReference]), 'The company gave back the refund of the charge made elsewhere.');
        $figures = $this->figuresOf($line);
        $this->assertGreaterThan(0, $figures->credited, 'The credit line names the imported line.');
        $orders = $this->app->make(RefundOrders::class);
        $whole = $orders->order($payment, new Money(2500, self::CURRENCY), null, 'The whole term.', ActedBy::person($admin));
        $this->assertInstanceOf(Refusal::class, $whole);
        $this->assertSame(RefusalCode::RefundTooLarge, $whole->code, 'The imported payment is not refunded whole a second time.');
        $this->assertSame($figures->standing(), $orders->refundable($payment), 'What may still go back is what the line stands at.');
        $void = $this->ledger()->adjust($this->stored(Invoice::class)->whereKey($line->invoice_id)->sole(), $line, LedgerAdjustmentType::Void, 2500, 'The whole term.', ActedBy::system());
        $this->assertInstanceOf(Refusal::class, $void);
        $this->assertSame(RefusalCode::NothingOwed, $void->code);
    }

    public function test_the_payer_s_own_read_of_a_payment_does_not_say_what_may_be_refunded(): void
    {
        $term = $this->paidThroughPlugin();
        [, $as] = $this->signedIn(person: $term['payer']);

        $this->callOperation('GET', '/api/v1/payments/'.$term['payment']->public_id, null, $as)->assertStatus(200)->assertJsonPath('id', $term['payment']->public_id)->assertJsonMissingPath('refundable');
        [, $admin] = $this->signedIn([Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $this->callOperation('GET', '/api/v1/payments/'.$term['payment']->public_id, null, $admin)->assertStatus(200)->assertJsonPath('refundable.amount', 2500);
    }

    /**
     * Hold that money that went back of the term's payment after a move down gave the term's line only what it
     * still stood at, and kept the remainder as not applied, so nothing went back twice.
     *
     * @param  array{line: InvoiceLine}  $term  The term.
     * @param  Refund|Refusal  $refund  The refund recorded.
     * @param  int  $rest  What the line stood at before.
     * @param  int  $went  What went back, in minor units.
     */
    private function assertTheLineTookOnlyTheRest(array $term, Refund|Refusal $refund, int $rest, int $went = 2500): void
    {
        $this->assertInstanceOf(Refund::class, $refund);
        $toLine = (int) $this->stored(RefundLine::class)->where('refund_id', $refund->id)->where('invoice_line_id', $term['line']->id)->sum('amount');
        $this->assertSame($rest, $toLine, 'The line takes only the rest.');
        $this->assertSame(0, $this->figuresOf($term['line'])->standing());
        $this->assertGreaterThan(0, $refund->unapplied_amount, 'What neither the line nor the payment\'s credit can take is kept as not applied.');
        $this->assertSame($went, $this->app->make(LedgerReader::class)->refundTotal($refund), 'The whole of what went back is recorded, on the line, on the payment\'s credit or as not applied.');
    }

    /**
     * Place an import source and install it, so a payment it brought names it.
     */
    private function importSource(): InstalledPlugin
    {
        $this->app->instance(HeldRecords::class, new HeldRecords);
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->enable($name);
    }

    /**
     * Raise a term of a membership for its days and pay it in cash.
     *
     * @param  Person  $payer  The payer.
     * @param  Membership  $membership  The membership.
     * @param  int  $amount  Its price.
     * @param  string  $from  Its first day.
     * @param  string  $through  Its last day.
     */
    private function termInvoice(Person $payer, Membership $membership, int $amount, string $from, string $through): Invoice
    {
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', new Money($amount, self::CURRENCY), new LineTerm($from, $through))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->ledgerRows->pay($invoice);

        return $invoice;
    }

    /**
     * A member like {@see paidThroughPlugin()}'s, moved down now by an admin, the refund to the card ending as a
     * word says and worked.
     *
     * @param  string  $refunds  How the refund ends at the company.
     * @return array{payer: Person, membership: Membership, line: InvoiceLine, payment: Payment, change: MembershipPlanChange, admin: Person, today: string}
     */
    private function movedDownNow(string $refunds): array
    {
        $term = $this->paidThroughPlugin($refunds);
        $admin = $this->people->person();
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($term['membership'], $term['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $change = $changes->change($term['membership'], $term['to'], PlanChangeTimeframe::Now, $term['today'], new Money($preview->refundAmount, self::CURRENCY), ShownPlanChange::of($changes, $term['membership'], $term['to'], PlanChangeTimeframe::Now), ActedBy::person($admin), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $this->work();

        return [...$term, 'change' => $change, 'admin' => $admin];
    }

    /**
     * A member like {@see paidThroughPlugin()}'s, moved up by the payer to a plan of 40.00, the charge paid.
     *
     * @return array{payer: Person, membership: Membership, line: InvoiceLine, payment: Payment, change: MembershipPlanChange, today: string}
     */
    private function movedUp(): array
    {
        $term = $this->paidThroughPlugin();
        $toPlan = $this->planOf(PlanTerm::Monthly, 4000);
        $change = $this->app->make(MembershipPlanChanges::class)->change($term['membership'], $toPlan, null, $term['today'], null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $term['membership'], $toPlan, null), ActedBy::person($term['payer']), false, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $this->work();
        $stored = $this->stored(MembershipPlanChange::class)->whereKey($change->id)->sole();
        $this->assertSame(PlanChangeState::Applied, $stored->state);

        return [...$term, 'change' => $stored];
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
