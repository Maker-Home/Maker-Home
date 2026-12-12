<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\AutomaticRefunds;
use App\Services\PaymentReports\RefundOrderedByColumn;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Payments\ChargeWorker;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationTarget;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * What a charge could not apply is refunded at once, to the method that paid, with nobody asked
 * (docs/design.md PAY-24, PAY-10, PAY-16, QUE-2, P7): one order by nobody, of the payment's credit awaiting a
 * decision and of no line, confirmed and carried out; on the ledger the payment, the credit and then the
 * refund taking the credit, no row changed; the payer told once, by `payment.unapplied`, and sent no
 * `refund.made`. Where no refund can be made, or it fails, the credit waits for the treasurer and the payer is
 * told it is held. A refund pending past the stuck age is reported and settled by hand.
 *
 * The clock is stopped, and moved by the test. The payment company is the fake one, through the plugin's
 * contract.
 */
final class AutomaticRefundsTest extends PaymentReportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_part_with_tax_on_its_line_refunds_only_the_rest_at_once_and_the_line_keeps_what_it_was_paid(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->payer($plugin);
        // An earlier charge of the same payer, which the refund must not go back through.
        $this->payments->charge($this->ledgerRows->invoice($payer, [500]));
        $this->work();
        $invoice = $this->ledgerRows->invoice($payer, [1000, 800], taxes: [0 => [['Sales tax', 70000, 70]]]);
        [$taxed, $other] = $this->linesOf($invoice);
        $charge = $this->outCharge($invoice);
        $this->ledger()->recordPayment(new NewPayment($payer, $this->ledgerRows->money(800), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), [$other]));

        $payment = $this->settled($charge);

        $this->assertSame(1870, $payment->amount);
        $order = $this->refundedAtOnce($payment, 800, [LedgerNotices::PAYMENT_RECEIVED, LedgerNotices::PAYMENT_UNAPPLIED]);
        $this->assertSame($charge->id, $order->charge_id, 'It goes back through the charge that paid.');
        $this->assertSame($charge->public_id, $this->provider->refundOf[$order->public_id], 'The company gave it back of that charge.');
        $this->assertSame(1070, $this->orders()->leftOf($payment)[$taxed->id], 'The taxed line keeps all it was paid, tax included.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_charge_whose_line_was_voided_while_out_is_refunded_at_once_once_a_report_prompts_it(): void
    {
        ['charge' => $charge, 'plugin' => $plugin] = $this->voidedWhileOut();
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $providerReference = (string) $this->provider->charges[$charge->public_id]->providerReference;

        $this->report($plugin, new PaymentReport(PaymentReportType::Charge, $providerReference, new \DateTimeImmutable('-1 minute'), $charge->public_id, null, PaymentOutcome::Succeeded, amount: new Money(1300, self::CURRENCY)));
        $this->work();

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->refundedAtOnce($payment, 1300, [LedgerNotices::PAYMENT_UNAPPLIED]);
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id);
        $this->assertSame(['$13.00 is being refunded to the payment method you used.'], array_map(static fn (array $sent): string => $sent['target']->parameters['outcome'], $this->told($payment)));
    }

    public function test_a_stuck_charge_settled_by_hand_is_refunded_at_once_by_nobody_and_the_trail_names_the_admin(): void
    {
        ['charge' => $charge] = $this->voidedWhileOut();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        [$admin, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView]);
        $this->reauthentications->given = true;
        $providerReference = (string) $this->provider->charges[$charge->public_id]->providerReference;

        $this->callOperationFromRead('POST', '/api/v1/charges/'.$charge->public_id.'/settle', ['outcome' => 'taken', 'providerReference' => $providerReference, 'takenOn' => $this->ledgerRows->day(-1)], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'succeeded');
        $this->work();

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertSame($this->ledgerRows->day(-1), $payment->received_on, 'The payment is on the day it was received.');
        $order = $this->refundedAtOnce($payment, 1300, [LedgerNotices::PAYMENT_UNAPPLIED]);
        $entry = DB::table('audit_entries')->where('record_public_id', $order->public_id)->orderBy('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'settleChargeByHand'], [$entry->actor_person_id, $entry->operation_id], 'The trail names whose act it ran in.');
    }

    public function test_no_refund_is_made_where_the_plugin_is_switched_off_and_the_credit_waits_with_the_held_words(): void
    {
        ['charge' => $charge, 'plugin' => $plugin] = $this->voidedWhileOut();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        // Switched off while the charge was under way, as no admin can: written straight to its row, and the
        // plugins read again.
        DB::transaction(function () use ($plugin): void {
            $record = $this->stored(PluginRecord::class)->where('name', $plugin->name())->sole();
            $record->state = PluginState::Off;
            $record->save();
        });
        $this->fakePlugin();
        $log = $this->logged();

        DB::transaction(fn (): Charge|Refusal => $this->actors->actingAs(FakeActorContext::person(), fn (): Charge|Refusal => $this->app->make(ChargeWorker::class)->settleByHand($charge, 'fake-ch-by-hand', $this->ledgerRows->day(0))));

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->heldForTheTreasurer($payment, $log, 'pluginNotOffered');
    }

    public function test_a_payment_recorded_by_hand_and_an_import_with_no_company_id_are_not_refunded_at_once(): void
    {
        $log = $this->logged();
        $payer = $this->people->person(name: 'Not Applied Payer');
        $cash = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money(900), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), []), 'What it paid for could not be given.');
        $this->assertInstanceOf(Payment::class, $cash);

        $this->assertNull(DB::transaction(fn (): ?RefundOrder => $this->atOnce()->ofUnapplied($cash)));
        $this->heldForTheTreasurer($cash, $log, 'notRefundableHere');

        $imported = $this->people->person();
        $this->actors->actAs(self::importActor());
        $brought = $this->ledger()->bringInvoice(new NewInvoice($imported, LedgerInvoiceType::Renewal, [new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, 'SampleMembership000000d', 'A term', $this->ledgerRows->money(3000)))], $this->ledgerRows->day(0), originKey: 'import.invoice.'.$imported->public_id));
        $this->assertInstanceOf(Invoice::class, $brought);
        [$line] = $this->linesOf($brought);
        $payment = $this->ledger()->bringPayment(new NewPayment($imported, $this->ledgerRows->money(3500), LedgerPaymentMethod::Plugin, 'import.payment.'.$imported->public_id, $this->ledgerRows->day(0), [$line], upTo: [$line->id => 3000], restAwaitsDecision: true));
        $this->actors->actAs(FakeActorContext::person());
        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertSame(500, $this->orders()->creditLeftOf($payment), 'The import left 500 awaiting a decision.');

        $this->assertNull(DB::transaction(fn (): ?RefundOrder => $this->atOnce()->ofUnapplied($payment)));
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count());
        $this->assertSame(2, count(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && ($entry['context']['code'] ?? null) === 'notRefundableHere')));
    }

    public function test_a_refund_at_once_the_company_declines_fails_and_the_treasurer_refunds_it_once_later(): void
    {
        ['payment' => $payment, 'charge' => $charge] = $this->unapplied('payerMustAct');

        $this->failedAndHeld($payment);
        $this->provider->refundsEnd[$charge->public_id] = 'succeeded';
        $this->confirmed($payment, 1300);
        $this->work();

        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $payment->id)->count(), 'Given back once.');
        $this->assertSame(1300, (int) $this->stored(RefundCredit::class)->where('credit_id', $this->creditOf($payment)->id)->sum('amount'));
        $this->assertNull($this->taskList()->reader()->find($payment->publicId()));
        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $payment->id)->whereNotNull('made_by_person_id')->count(), 'The treasurer made it.');
    }

    public function test_a_refund_at_once_the_company_fails_or_refuses_fails_and_the_credit_awaits_again(): void
    {
        ['payment' => $failed] = $this->unapplied('companyFault');
        $this->failedAndHeld($failed);

        // An admin settles the charge by hand with an id the company does not know, so the company refuses the refund.
        ['charge' => $charge] = $this->voidedWhileOut();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        DB::transaction(fn (): Charge|Refusal => $this->actors->actingAs(FakeActorContext::person(), fn (): Charge|Refusal => $this->app->make(ChargeWorker::class)->settleByHand($charge, 'fake-ch-not-known', $this->ledgerRows->day(0))));
        $this->work();
        $refused = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertSame('notFound', $this->failedAndHeld($refused)->detail);
    }

    public function test_a_refund_at_once_pending_for_a_day_is_reported_stuck_and_settled_by_hand_either_way(): void
    {
        ['payment' => $given] = $this->unapplied('pending');
        ['payment' => $notGiven] = $this->unapplied('pending');
        $orders = [$this->onlyOrder($given), $this->onlyOrder($notGiven)];
        foreach ($orders as $order) {
            $this->assertSame(PaymentReportsRefundState::Pending, $order->state);
        }
        $this->assertNull($this->taskList()->reader()->find($given->publicId()), 'While under way it holds the credit, so the task list leaves it out.');
        $this->assertInstanceOf(Refusal::class, $this->orders()->order($given, $this->ledgerRows->money(1), null, 'Again.', ActedBy::person($this->admin()[0])), 'Another order of it is too large.');

        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $log = $this->logged();
        $this->settleRefunds();
        $this->work();
        $this->assertNotSame([], array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['refundOrderId'] ?? null) === $orders[0]->public_id), 'It is reported stuck.');

        $worker = $this->app->make(RefundWorker::class);
        $later = $this->ledgerRows->day(0);
        DB::transaction(fn (): RefundOrder|Refusal => $worker->settleByHand($orders[0], 'fake-re-found-by-hand', $later));
        DB::transaction(fn (): RefundOrder|Refusal => $worker->settleByHand($orders[1], null, null));

        $this->assertSame([PaymentReportsRefundState::Succeeded, $later], [$this->fresh($orders[0])->state, $this->fresh($orders[0])->given_back_on]);
        $this->assertNotSame($given->received_on, $later, 'The refund is on the day it went back, after the day the payment was received.');
        $this->assertSame(1300, (int) $this->stored(RefundCredit::class)->where('credit_id', $this->creditOf($given)->id)->sum('amount'));
        $this->assertSame([], $this->noticesQueued($this->stored(Refund::class)->where('payment_id', $given->id)->sole()->public_id), 'No refund.made.');
        $this->assertNull($this->taskList()->reader()->find($given->publicId()));
        $this->assertSame(PaymentReportsRefundState::Failed, $this->fresh($orders[1])->state);
        $this->assertNotNull($this->taskList()->reader()->find($notGiven->publicId()), 'Not given back, it is back in the list.');
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED, LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($notGiven->public_id));
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $notGiven->public_id);
        $this->assertSame(LedgerNotices::PAYMENT_UNAPPLIED.'.'.$notGiven->public_id.'.held', $this->told($notGiven)[0]['origin']);
    }

    public function test_a_second_call_while_the_refund_is_under_way_orders_nothing_and_says_nothing(): void
    {
        ['payment' => $payment] = $this->unapplied('pending');
        $log = $this->logged();

        $this->assertNull(DB::transaction(fn (): ?RefundOrder => $this->atOnce()->ofUnapplied($payment)));

        $this->assertSame(1, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count());
        $this->assertSame([], $log->messages('warning'), 'Nothing awaits, so nothing is refused.');
    }

    public function test_while_the_migration_that_lets_an_order_name_nobody_is_pending_the_credit_waits_for_the_treasurer(): void
    {
        ['payment' => $payment] = $this->unapplied('neverWorks');
        $this->assertSame(1300, $this->orders()->creditLeftOf($payment), 'Its refund at once failed, so the credit awaits.');
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                // Rows other tests of the run left, ordered by nobody or by a key, could not exist under the old schema.
                DB::statement('ALTER TABLE refund_orders DROP CONSTRAINT refund_orders_confirmed');
                DB::table('refund_orders')->update(['ordered_by_integration_key_id' => null, 'confirmed_by_integration_key_id' => null]);
                DB::table('refund_orders')->whereNull('ordered_by_person_id')->update(['ordered_by_person_id' => DB::raw('person_id')]);
                DB::statement('ALTER TABLE refund_orders ALTER COLUMN ordered_by_person_id SET NOT NULL');
            });
            $this->swap(RefundOrderedByColumn::class, new RefundOrderedByColumn($this->app->make(ConnectionResolverInterface::class)));
            $log = $this->logged();
            $orders = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count();

            $this->assertNull($this->atOnce()->ofUnapplied($payment));

            $this->assertSame($orders, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count(), 'Nothing is ordered.');
            $this->assertNotSame([], array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && ($entry['context']['paymentId'] ?? null) === $payment->public_id));
            $this->assertNotNull($this->taskList()->reader()->find($payment->publicId()));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Assert a payment was refunded at once of exactly its credit awaiting a decision, as PAY-24 says, and
     * answer the one order.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  What its credit was, in minor units.
     * @param  list<string>  $notices  The ledger's notices about the payment.
     */
    private function refundedAtOnce(Payment $payment, int $amount, array $notices): RefundOrder
    {
        $order = $this->onlyOrder($payment);
        $this->assertSame([PaymentReportsRefundState::Succeeded, null, null, null, null, null, $amount, $amount, []], [
            $order->state, $order->ordered_by_person_id, $order->ordered_by_integration_key_id, $order->confirmed_by_person_id, $order->confirmed_by_integration_key_id, $order->credit_id, $order->amount, $order->credit_amount, $this->orders()->linesOf($order),
        ], 'One order by nobody, of the credit, confirmed and carried out.');
        $this->assertTrue(AutomaticRefunds::isAtOnce($order));
        $credit = $this->creditOf($payment);
        $this->assertSame([$amount, true], [$credit->amount, $credit->awaiting_decision], 'The credit is as it was written.');
        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([$order->public_id, null, null], [$refund->reference, $refund->made_by_person_id, $refund->made_by_integration_key_id]);
        $this->assertSame([$amount, 0], [(int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->where('credit_id', $credit->id)->sum('amount'), $this->stored(RefundLine::class)->where('refund_id', $refund->id)->count()], 'It took the credit and no line.');
        $this->assertSame([$payment->id, true], [$credit->from_payment_id, $credit->id < $refund->id || $refund->created_at >= $credit->created_at], 'The payment, its credit, then the refund taking it.');
        $this->assertSame($notices, $this->noticesQueued($payment->public_id));
        $this->assertSame([], $this->noticesQueued($refund->public_id), 'No refund.made.');
        $this->assertNull($this->taskList()->reader()->find($payment->publicId()), 'Nothing waits for the treasurer.');
        $this->assertSame(0, $this->orders()->creditLeftOf($payment));

        return $order;
    }

    /**
     * Assert a payment's refund at once failed, its credit awaits again in the treasurer's task list, and its
     * payer was told again, with the held words; answer the order.
     *
     * @param  Payment  $payment  The payment.
     */
    private function failedAndHeld(Payment $payment): RefundOrder
    {
        $order = $this->onlyOrder($payment);
        $this->assertSame(PaymentReportsRefundState::Failed, $order->state);
        $this->assertSame(1300, $this->orders()->creditLeftOf($payment), 'The credit awaits again.');
        $this->assertNotNull($this->taskList()->reader()->find($payment->publicId()));
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED, LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'The message is pushed again.');
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id);
        $told = $this->told($payment);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED.'.'.$payment->public_id.'.held', '$13.00 is held as credit until an admin decides whether to refund it or let you spend it.'], [$told[0]['origin'], $told[0]['target']->parameters['outcome']]);

        return $order;
    }

    /**
     * Assert no refund was ordered of a payment, the refusal was logged at warning with its id and code, and
     * the credit waits in the treasurer's task list with the held words.
     *
     * @param  Payment  $payment  The payment.
     * @param  MemoryLogger  $log  The log.
     * @param  string  $code  The refusal's code.
     */
    private function heldForTheTreasurer(Payment $payment, MemoryLogger $log, string $code): void
    {
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->count(), 'No order.');
        $this->assertNotSame([], array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && ($entry['context']['paymentId'] ?? null) === $payment->public_id && ($entry['context']['code'] ?? null) === $code));
        $this->assertNotNull($this->taskList()->reader()->find($payment->publicId()));
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id);
        $this->assertSame(LedgerNotices::PAYMENT_UNAPPLIED.'.'.$payment->public_id.'.held', $this->told($payment)[0]['origin'] ?? null);
    }

    /**
     * The one refund order of a payment.
     *
     * @param  Payment  $payment  The payment.
     */
    private function onlyOrder(Payment $payment): RefundOrder
    {
        return $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
    }

    /**
     * A renewal's charge of one line of 1300 sent with its answer lost, whose line was voided before the
     * answer was read.
     *
     * @param  string  $refunds  How a refund of the charge ends at the company.
     * @return array{charge: Charge, plugin: InstalledPlugin, line: InvoiceLine}
     */
    private function voidedWhileOut(string $refunds = 'succeeded'): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->payer($plugin, $refunds);
        $invoice = $this->ledgerRows->invoice($payer, [1300]);
        [$line] = $this->linesOf($invoice);
        $charge = $this->outCharge($invoice);
        $void = DB::transaction(fn (): mixed => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 1300, 'Ended.', ActedBy::person($this->people->person())));
        $this->assertNotInstanceOf(Refusal::class, $void);

        return ['charge' => $charge, 'plugin' => $plugin, 'line' => $line];
    }

    /**
     * A charge whose line was voided while it was out, settled, so its payment is unapplied.
     *
     * @param  string  $refunds  How a refund of the charge ends at the company.
     * @return array{charge: Charge, payment: Payment}
     */
    private function unapplied(string $refunds = 'succeeded'): array
    {
        ['charge' => $charge] = $this->voidedWhileOut($refunds);

        return ['charge' => $charge, 'payment' => $this->settled($charge)];
    }

    /**
     * A payer with a saved method of the fake plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $refunds  How a refund to the method ends at the company.
     */
    private function payer(InstalledPlugin $plugin, string $refunds = 'succeeded'): Person
    {
        $payer = $this->people->person(name: 'Not Applied Payer');
        $method = $this->fakeMethod();
        $this->provider->methodRefundsEnd[$method->token] = $refunds;
        $this->payments->savedMethod($payer, $plugin, $method);

        return $payer;
    }

    /**
     * A charge of an invoice, sent and taken at the company, its answer lost.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function outCharge(Invoice $invoice): Charge
    {
        $charge = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->provider->actsWithoutAnswering = [];
        $this->assertSame(PaymentsChargeState::Sending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        return $charge;
    }

    /**
     * Settle a charge whose answer was lost, as the settling job and the worker do, and its payment.
     *
     * @param  Charge  $charge  The charge.
     */
    private function settled(Charge $charge): Payment
    {
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        return $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
    }

    /**
     * A logger that records in memory, given to the workers of payments and of refunds from now on.
     */
    private function logged(): MemoryLogger
    {
        $log = $this->recordedLog();
        $this->forgetWorkers();

        return $log;
    }

    /**
     * The one place a refund is ordered at once.
     */
    private function atOnce(): AutomaticRefunds
    {
        return $this->app->make(AutomaticRefunds::class);
    }

    /**
     * The credit a payment left.
     *
     * @param  Payment  $payment  The payment.
     */
    private function creditOf(Payment $payment): Credit
    {
        return $this->stored(Credit::class)->where('from_payment_id', $payment->id)->whereNull('given_back_of_line_id')->sole();
    }

    /**
     * The messages of a payment not applied handed to the notifier about one payment.
     *
     * @param  Payment  $payment  The payment.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function told(Payment $payment): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === LedgerNotices::PAYMENT_UNAPPLIED && str_starts_with($sent['origin'], LedgerNotices::PAYMENT_UNAPPLIED.'.'.$payment->public_id.'.')));
    }

    /**
     * The treasurer's task list of payments with no member.
     */
    private function taskList(): TaskListDeclaration
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsWithNoMember);
        $this->assertNotNull($taskList);

        return $taskList;
    }
}
