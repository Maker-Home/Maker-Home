<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationTarget;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * A charge pays what it can, and the payer is told once what it could not (docs/design.md PAY-24, PAY-10,
 * PAY-16, QUE-2, QUE-3): each line is paid up to its part of the charge and what is left awaits a decision,
 * with the sentence the payer is told as its reason; a payment of which nothing was applied sends no
 * receipt; the payer is sent one `payment.unapplied`, whose outcome is worked out when it is sent; a charge
 * recorded twice is one payment, one credit and one message; a payment recorded by hand and an import are as
 * before; and the treasurer's task list leaves out a payment while refunds under way hold all that awaits.
 *
 * The clock is stopped, and moved by the test. The payment company is the fake one, through the plugin's
 * contract.
 */
final class PaymentNotAppliedTest extends PaymentReportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_renewal_whose_line_was_voided_while_its_charge_was_out_pays_nothing_and_its_payer_is_told_it_is_refunded(): void
    {
        ['payment' => $payment, 'line' => $line] = $this->voidedWhileOut();

        $this->assertSame(0, $this->stored(PaymentAllocation::class)->where('payment_id', $payment->id)->count(), 'Nothing is paid.');
        $credit = $this->creditOf($payment);
        $this->assertSame([1300, true, "{$line->words} was already paid or is no longer owed."], [$credit->amount, $credit->awaiting_decision, $credit->reason]);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'No receipt for nothing applied; one message.');
        $this->assertSame(1, $this->hooksAbout('payment.succeeded', 'paymentId', $payment->public_id), 'It is announced as any payment is.');

        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id);
        $told = $this->told($payment);
        $this->assertCount(1, $told);
        $this->assertSame(LedgerNotices::PAYMENT_UNAPPLIED.'.'.$payment->public_id.'.refunding', $told[0]['origin']);
        $this->assertSame([
            'name' => 'Not Applied Payer',
            'organization' => $told[0]['target']->parameters['organization'],
            'amount' => '$13.00',
            'reason' => "{$line->words} was already paid or is no longer owed.",
            'outcome' => '$13.00 is being refunded to the payment method you used.',
        ], ApiTestCase::withoutTags($told[0]['target']->parameters));
        $this->assertNull($this->taskList()->reader()->find($payment->publicId()), 'Refunded at once, it never waits in the treasurer\'s list.');
    }

    public function test_a_charge_of_two_lines_one_paid_another_way_pays_the_other_in_full_and_the_rest_awaits(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->payer($plugin);
        $handler = $this->handlerOf(InvoiceLineType::ClassSeat);
        $invoice = $this->ledgerRows->invoice($payer, [1000, 800], InvoiceLineType::ClassSeat);
        [$first, $second] = $this->linesOf($invoice);
        $charge = $this->outCharge($invoice);
        $cash = $this->ledger()->recordPayment(new NewPayment($payer, $this->ledgerRows->money(800), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), [$second]));
        $this->assertInstanceOf(Payment::class, $cash);

        $payment = $this->settled($charge);

        $this->assertSame([$first->id => 1000], $this->allocated($payment));
        $this->assertSame([$second->id, $first->id], array_map(static fn (PaidLine $paid): int => $paid->line->id, $handler->lines()), 'The other line\'s handler runs when the charge pays it in full.');
        $credit = $this->creditOf($payment);
        $this->assertSame([800, true, "{$second->words} was already paid or is no longer owed."], [$credit->amount, $credit->awaiting_decision, $credit->reason]);
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED, LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'A part sends the receipt and the message.');
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id);
        $this->assertSame(['$18.00', '$8.00 is being refunded to the payment method you used.'], [$this->told($payment)[0]['target']->parameters['amount'], $this->told($payment)[0]['target']->parameters['outcome']]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount, 'The rest is not credit to spend.');
    }

    public function test_a_handler_that_throws_keeps_the_whole_charge_awaiting_with_the_line_that_could_not_be_completed(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->payer($plugin);
        $this->handlerOf(InvoiceLineType::ClassSeat)->throws = true;
        $invoice = $this->ledgerRows->invoice($payer, [1800], InvoiceLineType::ClassSeat);
        [$line] = $this->linesOf($invoice);
        $charge = $this->payments->charge($invoice);

        $this->work();

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertSame([], $this->allocated($payment));
        $credit = $this->creditOf($payment);
        $this->assertSame([1800, true, "{$line->words} could not be completed."], [$credit->amount, $credit->awaiting_decision, $credit->reason]);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id));
    }

    public function test_the_same_charge_recorded_twice_is_one_payment_one_credit_and_one_message(): void
    {
        ['payment' => $payment, 'charge' => $charge, 'invoice' => $invoice, 'payer' => $payer] = $this->voidedWhileOut();
        $lines = $this->linesOf($invoice);
        $again = new NewPayment($payer, new Money($charge->amount, $charge->currency), LedgerPaymentMethod::Plugin, $charge->public_id, $this->ledgerRows->day(0), $lines, pluginId: $payment->plugin, upTo: [$lines[0]->id => 1300], restAwaitsDecision: true);

        $this->assertSame($payment->id, $this->asPayment($this->ledger()->recordPayment($again))->id);
        $this->assertSame($payment->id, $this->asPayment($this->ledger()->recordAwaitingDecision($again, 'Recorded again.'))->id);

        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame(1, $this->stored(Credit::class)->where('from_payment_id', $payment->id)->count());
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id));
    }

    public function test_a_payment_recorded_by_hand_and_an_import_keep_what_they_pay_beyond_as_credit_to_spend_as_before(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1000]);
        $hand = $this->ledger()->recordExternalPayment($invoice, $this->ledgerRows->money(1500), LedgerExternalMethod::Cash, $this->ledgerRows->day(0), null, ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Payment::class, $hand);
        $credit = $this->creditOf($hand);
        $this->assertSame([500, false, 'Paid beyond what was owed.'], [$credit->amount, $credit->awaiting_decision, $credit->reason]);
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED], $this->noticesQueued($hand->public_id));

        $jobs = DB::table('jobs')->count();
        $imported = $this->people->person();
        $this->actors->actAs(self::importActor());
        $brought = $this->ledger()->bringInvoice(new NewInvoice($imported, LedgerInvoiceType::Renewal, [new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, 'SampleMembership000000c', 'A term', $this->ledgerRows->money(3000)))], $this->ledgerRows->day(0), originKey: 'import.invoice.'.$imported->public_id));
        $this->assertInstanceOf(Invoice::class, $brought);
        $payment = $this->ledger()->bringPayment(new NewPayment($imported, $this->ledgerRows->money(3500), LedgerPaymentMethod::Plugin, 'import.payment.'.$imported->public_id, $this->ledgerRows->day(0), $this->linesOf($brought)));
        $this->actors->actAs(FakeActorContext::person());
        $this->assertInstanceOf(Payment::class, $payment);
        $credit = $this->creditOf($payment);
        $this->assertSame([500, false, 'Paid beyond what was owed.'], [$credit->amount, $credit->awaiting_decision, $credit->reason]);
        $this->assertSame($jobs, DB::table('jobs')->count(), 'An import tells nobody.');
    }

    public function test_the_task_list_leaves_out_a_payment_while_refunds_under_way_hold_all_that_awaits_and_lists_one_they_hold_part_of(): void
    {
        ['payment' => $part] = $this->voidedWhileOut('neverWorks');
        $reader = $this->taskList()->reader();
        $count = $reader->count();

        ['payment' => $whole] = $this->voidedWhileOut('pending');
        $this->confirmed($part, 500);

        $this->assertNull($reader->find($whole->publicId()), 'A refund under way holds all of it, so it waits for that refund.');
        $this->assertNotNull($reader->find($part->publicId()), 'One holding part leaves the rest to the treasurer.');
        $this->assertSame($count, $reader->count());
        $this->assertSame(1, count(array_filter($reader->list(), static fn (TaskDetails $item): bool => $item->recordId->value === $part->public_id)), 'Listed once.');
    }

    public function test_the_outcome_is_read_when_the_message_is_sent_and_only_a_refund_ordered_by_nobody_is_being_refunded(): void
    {
        ['payment' => $bySystem] = $this->voidedWhileOut();
        ['payment' => $byPerson] = $this->voidedWhileOut('neverWorks', 'succeeded');
        $this->confirmed($byPerson, 1300);

        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $bySystem->public_id);
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $byPerson->public_id);

        $system = $this->told($bySystem);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED.'.'.$bySystem->public_id.'.refunding', '$13.00 is being refunded to the payment method you used.'], [$system[0]['origin'], $system[0]['target']->parameters['outcome']]);
        $person = $this->told($byPerson);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED.'.'.$byPerson->public_id.'.held', '$13.00 is held as credit until an admin decides whether to refund it or let you spend it.'], [$person[0]['origin'], $person[0]['target']->parameters['outcome']]);

        $this->work();
        $this->assertSame(1300, (int) $this->stored(RefundCredit::class)->whereIn('credit_id', [$this->creditOf($bySystem)->id])->sum('amount'), 'Once the system\'s refund went back, it still reads as refunded.');
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $bySystem->public_id);
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED.'.'.$bySystem->public_id.'.refunding'], array_values(array_unique(array_map(static fn (array $sent): string => $sent['origin'], $this->told($bySystem)))), 'Sent again, it names the same record, so the notifier sends it once.');
    }

    public function test_a_refund_naming_no_lines_of_a_part_takes_the_credit_awaiting_and_no_line_so_nothing_is_left_to_release(): void
    {
        ['payment' => $payment, 'lines' => [$given]] = $this->part('neverWorks', 'succeeded');
        [$admin] = $this->admin();

        $order = $this->confirmed($payment, 800);
        $this->assertSame([800, []], [$this->fresh($order)->credit_amount, $this->orders()->linesOf($order)], 'It takes the credit, and nothing of the line that was given.');
        $this->assertNull($this->taskList()->reader()->find($payment->publicId()), 'Held whole by the refund, it waits for it.');
        $this->work();

        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([800, 0], [(int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'), $this->stored(RefundLine::class)->where('refund_id', $refund->id)->count()]);
        $this->assertSame(1000, $this->orders()->leftOf($payment)[$given->id], 'The line that was given keeps its money.');
        $this->assertNull($this->taskList()->reader()->find($payment->publicId()), 'Nothing awaits a decision.');
        $this->assertNull($this->ledger()->releaseCredit($payment, 'Keep it.', ActedBy::person($admin)), 'Nothing is left to release.');
    }

    public function test_a_refund_naming_no_lines_larger_than_the_credit_takes_it_whole_and_the_rest_from_the_lines(): void
    {
        ['payment' => $payment, 'lines' => [$given]] = $this->part('neverWorks', 'succeeded');

        $order = $this->confirmed($payment, 1000);
        $this->assertSame(800, $this->fresh($order)->credit_amount);
        $this->assertSame([[$given->id, 200]], array_map(static fn (RefundOrderLine $line): array => [$line->invoice_line_id, $line->amount], $this->orders()->linesOf($order)));
        $this->work();

        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame(800, (int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->sum('amount'));
        $this->assertSame(200, (int) $this->stored(RefundLine::class)->where('refund_id', $refund->id)->where('invoice_line_id', $given->id)->sum('amount'));
    }

    public function test_an_order_naming_the_credit_awaiting_a_decision_takes_it(): void
    {
        ['payment' => $payment] = $this->part('neverWorks', 'succeeded');
        [$admin] = $this->admin();

        $order = $this->orders()->order($payment, $this->ledgerRows->money(800), null, 'The rest goes back.', ActedBy::person($admin), credit: $this->creditOf($payment));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $this->orders()->confirm($order, ActedBy::person($admin)));
        $this->work();

        $refund = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([800, 0], [(int) $this->stored(RefundCredit::class)->where('refund_id', $refund->id)->where('credit_id', $this->creditOf($payment)->id)->sum('amount'), $this->stored(RefundLine::class)->where('refund_id', $refund->id)->count()]);
    }

    public function test_a_payment_with_no_credit_is_refunded_from_its_lines_as_before(): void
    {
        ['payment' => $payment] = $this->paid([1800]);

        $order = $this->confirmed($payment, 500);

        $this->assertSame(0, $this->fresh($order)->credit_amount);
        $this->assertSame([500], array_map(static fn (RefundOrderLine $line): int => $line->amount, $this->orders()->linesOf($order)));
    }

    public function test_a_refund_of_the_credit_that_fails_brings_the_payment_back_to_the_treasurers_task_list(): void
    {
        ['payment' => $payment] = $this->voidedWhileOut('neverWorks');
        $this->systemRefund($payment, 1300);
        $this->assertNull($this->taskList()->reader()->find($payment->publicId()));

        $this->work();

        $this->assertNotNull($this->taskList()->reader()->find($payment->publicId()), 'The refund failed, so the credit awaits a decision again.');
        $this->runNotice(LedgerNotices::PAYMENT_UNAPPLIED, $payment->public_id);
        $this->assertSame(LedgerNotices::PAYMENT_UNAPPLIED.'.'.$payment->public_id.'.held', $this->told($payment)[0]['origin']);
    }

    public function test_a_charge_that_pays_more_than_its_lines_parts_tells_its_payer_in_words_of_their_own(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1000]);
        [$line] = $this->linesOf($invoice);

        $payment = $this->asPayment($this->ledger()->recordPayment(new NewPayment($payer, $this->ledgerRows->money(1500), LedgerPaymentMethod::Plugin, 'charge.'.$this->unknownId()->value, $this->ledgerRows->day(0), [$line], pluginId: $this->unknownId()->value, upTo: [$line->id => 1000], restAwaitsDecision: true)));

        $credit = $this->creditOf($payment);
        $this->assertSame([500, true, 'More was paid than was owed.'], [$credit->amount, $credit->awaiting_decision, $credit->reason]);
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED, LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id));
    }

    /**
     * A charge of two lines of 1000 and 800 whose second was paid in cash while the charge was out, so the
     * charge paid the first and left 800 awaiting a decision, which was refunded at once.
     *
     * @param  string  $refunds  How the refund made at once ends at the company.
     * @param  ?string  $later  How a refund of the charge ordered after it ends; null for the same.
     * @return array{payment: Payment, lines: list<InvoiceLine>}
     */
    private function part(string $refunds = 'succeeded', ?string $later = null): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->payer($plugin, $refunds);
        $invoice = $this->ledgerRows->invoice($payer, [1000, 800]);
        $lines = $this->linesOf($invoice);
        $charge = $this->outCharge($invoice);
        $this->asPayment($this->ledger()->recordPayment(new NewPayment($payer, $this->ledgerRows->money(800), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), [$lines[1]])));
        $payment = $this->settled($charge);
        $this->assertSame(800, $this->creditOf($payment)->amount);
        $this->provider->refundsEnd[$charge->public_id] = $later ?? $refunds;

        return ['payment' => $payment, 'lines' => $lines];
    }

    /**
     * A renewal's charge of one line of 1300, sent with no answer, whose line was voided before its answer was
     * read, so the charge recorded nothing of it and refunded it at once.
     *
     * @param  string  $refunds  How the refund made at once ends at the company.
     * @param  ?string  $later  How a refund of the charge ordered after it ends; null for the same.
     * @return array{payment: Payment, charge: Charge, invoice: Invoice, line: InvoiceLine, payer: Person}
     */
    private function voidedWhileOut(string $refunds = 'succeeded', ?string $later = null): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->payer($plugin, $refunds);
        $invoice = $this->ledgerRows->invoice($payer, [1300]);
        [$line] = $this->linesOf($invoice);
        $charge = $this->outCharge($invoice);
        $void = DB::transaction(fn (): mixed => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 1300, 'Ended.', ActedBy::person($this->people->person())));
        $this->assertNotInstanceOf(Refusal::class, $void);

        $payment = $this->settled($charge);
        $this->provider->refundsEnd[$charge->public_id] = $later ?? $refunds;

        return ['payment' => $payment, 'charge' => $this->stored(Charge::class)->whereKey($charge->id)->sole(), 'invoice' => $invoice, 'line' => $line, 'payer' => $payer];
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
     * A renewal's charge of an invoice, sent and taken at the company, its answer lost.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function outCharge(Invoice $invoice): Charge
    {
        $charge = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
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
        $this->provider->actsWithoutAnswering = [];
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);

        return $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
    }

    /**
     * A refund of a payment's credit that nobody ordered, ordered and confirmed, not yet carried out.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  What goes back, in minor units.
     */
    private function systemRefund(Payment $payment, int $amount): RefundOrder
    {
        $order = $this->orders()->order($payment, $this->ledgerRows->money($amount), null, 'Could not be given.', ActedBy::system());
        $this->assertInstanceOf(RefundOrder::class, $order);
        $confirmed = $this->orders()->confirm($order, ActedBy::system());
        $this->assertInstanceOf(RefundOrder::class, $confirmed);

        return $confirmed;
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
     * What a payment paid of each line, by the line's row key.
     *
     * @param  Payment  $payment  The payment.
     * @return array<int, int>
     */
    private function allocated(Payment $payment): array
    {
        $paid = [];
        foreach ($this->stored(PaymentAllocation::class)->where('payment_id', $payment->id)->orderBy('id')->get() as $allocation) {
            $paid[$allocation->invoice_line_id] = $allocation->amount;
        }

        return $paid;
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
     * A payment the ledger answered, never a refusal.
     *
     * @param  Payment|Refusal  $result  The answer.
     */
    private function asPayment(Payment|Refusal $result): Payment
    {
        $this->assertInstanceOf(Payment::class, $result);

        return $result;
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
