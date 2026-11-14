<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerAdjustmentKind;
use App\Enums\Ledger\LedgerInvoiceKind;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerLineState;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\People\Person;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Audit\AuditPathViolation;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LedgerSettings;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PaidLineHandlerFailed;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeActorContext;
use Tests\Support\Ledger\RecordingPaidLineHandler;

/**
 * The ledger's writer and reader (docs/design.md PAY-5, PAY-12, PAY-16, PAY-41, PAY-42, PAY-69, P6, P7,
 * MEM-14, MIG-22): rows are only added, every figure is the sum of the rows, the handler of a line paid
 * in full runs once and inside the transaction of the write that leaves it paid in full, whatever the
 * order of the rows, a void gives back as credit what paid the line, the same call made twice moves money
 * once, a rolled-back change leaves nothing behind, an import's rows say nothing to anyone, and a merge
 * moves who a row belongs to and nothing else.
 */
final class LedgerWriterTest extends LedgerTestCase
{
    public function test_no_ledger_row_is_ever_updated_or_deleted(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [1000, 400], taxes: [0 => [['Sales tax', 70000, 70]]]);
        $this->ledger()->raise(new NewInvoice($this->payerOf($invoice), LedgerInvoiceKind::ByHand, [
            new PricedLine(new DueItem(InvoiceLineKind::Fee, 'SampleThing00000000000a', 'A discounted fee', $this->ledgerRows->money(500)), [new PriceAdjustment($this->ledgerRows->money(-100), 'A sample code.', 'sampleRule')]),
        ], $this->ledgerRows->day(0)));
        [$first, $second] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 1100);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $second, LedgerAdjustmentKind::Waive, 100, 'Forgiven.', null));
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Given back.', [new RefundPart($first, 107)])));
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($this->payerOf($invoice), $this->ledgerRows->money(300), 'Goodwill.'));
        $order = $this->ledger()->orderPayout($this->payerOf($invoice), $this->ledgerRows->money(200), LedgerOutsideMethod::Check, null, $this->people->person());
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $this->assertInstanceOf(CreditPayout::class, $this->ledger()->confirmPayout($order, $this->people->person()));

        $models = [Invoice::class, InvoiceLine::class, InvoiceLinePriceChange::class, InvoiceLineTax::class, InvoiceAdjustment::class, Payment::class, PaymentAllocation::class, Credit::class, Refund::class, RefundLine::class, CreditPayoutOrder::class, CreditPayout::class];
        foreach ($models as $model) {
            /** @var Model $row */
            $row = (new $model)->newQuery()->orderByDesc('id')->firstOrFail();
            $row->setAttribute('created_at', $row->getAttribute('created_at')->subDay());
            $this->assertRefused(static fn (): bool => DB::transaction(static fn (): bool => $row->save()), "{$model} refuses an update.");
            $fresh = (new $model)->newQuery()->whereKey($row->getKey())->firstOrFail();
            $this->assertRefused(static fn (): ?bool => DB::transaction(static fn (): ?bool => $fresh->delete()), "{$model} refuses a delete.");
            $this->assertSame(1, (new $model)->newQuery()->whereKey($row->getKey())->count());
        }
        $this->assertRefused(static fn (): int => DB::transaction(static fn (): int => DB::table('payments')->where('id', $payment->id)->update(['amount' => 1])), 'A statement around the trait is refused.');
    }

    public function test_what_is_owed_is_the_sum_of_the_rows_after_every_kind_of_row(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1000, 500, -200], taxes: [0 => [['Sales tax', 70000, 70]]]);
        $reader = $this->app->make(LedgerReader::class);
        [$taxed, $plain, $credit] = $this->linesOf($invoice);

        $this->assertSame(1370, $reader->view($invoice)->owed(), 'The line that gives back is spent on the others as it is raised.');
        $this->assertSame(LedgerLineState::Credit, $reader->figures([$credit->id])[$credit->id]->state());
        $this->assertSame(LedgerInvoiceState::PartPaid, $reader->view($invoice)->state());

        $payment = $this->ledgerRows->pay($invoice, 300);
        $this->assertSame(1070, $reader->view($invoice)->owed());
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $plain, LedgerAdjustmentKind::Waive, 100, 'Forgiven.', null));
        $this->assertSame(970, $reader->view($invoice)->owed());
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Given back.', [new RefundPart($taxed, 107)])));
        $this->assertSame(970, $reader->view($invoice)->owed(), 'A refund leaves what is owed where it was.');
        $this->assertSame(['refunded' => 107, 'charged' => 1070], ['refunded' => $reader->figures([$taxed->id])[$taxed->id]->refunded, 'charged' => $reader->figures([$taxed->id])[$taxed->id]->charged()]);
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(150), 'Goodwill.'));
        $this->assertSame(150, $this->ledger()->spendCredit($invoice));
        $this->assertSame(820, $reader->view($invoice)->owed());

        $second = $this->ledgerRows->invoice($payer, [400], dueInDays: -1);
        $outside = $this->ledger()->recordOutsidePayment($second, $this->ledgerRows->money(450), LedgerOutsideMethod::Cash, $this->ledgerRows->day(0), 'At the desk.', null);
        $this->assertInstanceOf(Payment::class, $outside);
        $sum = (int) DB::table('invoice_lines')->whereIn('invoice_id', [$invoice->id, $second->id])->where('amount', '>', 0)->sum('amount')
            + (int) DB::table('invoice_line_taxes')->whereIn('invoice_line_id', [$taxed->id])->sum('amount')
            - (int) DB::table('invoice_adjustments')->where('invoice_line_id', $plain->id)->sum('amount')
            - (int) DB::table('payment_allocations')->whereIn('invoice_line_id', $this->stored(InvoiceLine::class)->select('id')->whereIn('invoice_id', [$invoice->id, $second->id]))->sum('amount');
        $balance = $reader->balance($payer);
        $this->assertSame(820, $sum);
        $this->assertSame(['owed' => 820, 'overdue' => 0, 'inCredit' => 50], ['owed' => $balance->owed->amount, 'overdue' => $balance->overdue->amount, 'inCredit' => $balance->inCredit->amount], 'What is paid beyond the second invoice is credit; it is paid, so nothing is overdue.');
        $this->assertSame(LedgerInvoiceState::Paid, $reader->view($second)->state());
        $this->assertFalse($reader->view($second)->overdue());
    }

    public function test_a_line_paid_in_two_parts_runs_its_handler_once_on_the_second(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::MembershipTerm);
        $invoice = $this->ledgerRows->invoice(amounts: [2000, 500], kind: InvoiceLineKind::MembershipTerm, forId: 'SampleMembership000000a');
        [$term] = $this->linesOf($invoice);

        $first = $this->ledgerRows->pay($invoice, 1200);
        $this->assertSame([], $handler->paid);
        $second = $this->ledgerRows->pay($invoice, 1000);

        $this->assertCount(1, $handler->paid, 'The term is paid on the second payment, and the other line is not paid in full yet.');
        $this->assertSame($term->id, $handler->lines()[0]->line->id);
        $this->assertSame($second->id, $handler->lines()[0]->payment?->id);
        $this->assertNotSame($first->id, $second->id);
        $this->ledgerRows->pay($invoice, 300);
        $this->assertCount(2, $handler->paid, 'The second line runs it once too, when it is paid in full.');
    }

    public function test_a_handler_that_throws_leaves_the_payment_as_credit_awaiting_a_decision(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::ServiceTerm);
        $handler->throws = true;
        $invoice = $this->ledgerRows->invoice(amounts: [900], kind: InvoiceLineKind::ServiceTerm, forId: 'SampleHolding000000000a');

        $payment = $this->ledgerRows->pay($invoice);

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(900, $reader->view($invoice)->owed(), 'The line is not paid: its handler could not take it.');
        $this->assertSame(0, $this->stored(PaymentAllocation::class)->where('payment_id', $payment->id)->count());
        $credit = $this->stored(Credit::class)->where('from_payment_id', $payment->id)->sole();
        $this->assertSame([900, true], [$credit->amount, $credit->awaiting_decision]);
        $balance = $reader->balance($this->payerOf($invoice));
        $this->assertSame([0, 900], [$balance->inCredit->amount, $balance->awaitingDecision->amount], 'A credit awaiting a decision is not spent by itself.');
        $this->assertSame(1, $this->hooksAbout('payment.succeeded', 'paymentId', $payment->public_id), 'The payment is still a payment received.');
    }

    public function test_the_same_call_made_twice_raises_one_invoice_and_moves_money_once(): void
    {
        $payer = $this->people->person();
        $line = new PricedLine(new DueItem(InvoiceLineKind::Fee, $payer->public_id, 'A fee', $this->ledgerRows->money(800)));
        $raise = fn (): Invoice|Refusal => $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0), originKey: 'renewal.'.$payer->public_id.'.today'));

        $invoice = $raise();
        $again = $raise();
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertInstanceOf(Invoice::class, $again);
        $this->assertSame($invoice->id, $again->id);
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());

        $payment = $this->ledgerRows->pay($invoice, 800, 'charge.same-reference-'.$payer->public_id);
        $repeat = $this->ledgerRows->pay($invoice, 800, 'charge.same-reference-'.$payer->public_id);
        $this->assertSame($payment->id, $repeat->id);
        $this->assertSame(800, (int) $this->stored(PaymentAllocation::class)->where('payment_id', $payment->id)->sum('amount'));
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'Nothing was paid a second time to be kept as credit.');
        $this->assertSame(1, $this->hooksAbout('payment.succeeded', 'paymentId', $payment->public_id));

        $refund = new NewRefund($payment, 'refund.same-reference-'.$payer->public_id, 'Given back.', [new RefundPart($this->linesOf($invoice)[0], 300)]);
        $this->assertSame($this->ledger()->refund($refund)->id ?? null, $this->ledger()->refund($refund)->id ?? null);
        $this->assertSame(300, (int) $this->stored(RefundLine::class)->whereIn('refund_id', $this->stored(Refund::class)->select('id')->where('payment_id', $payment->id))->sum('amount'));
        $tooMuch = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Too much.', [new RefundPart($this->linesOf($invoice)[0], 501)]));
        $this->assertInstanceOf(Refusal::class, $tooMuch);
        $this->assertSame(RefusalCode::RefundTooLarge, $tooMuch->code);
    }

    public function test_a_rolled_back_change_leaves_no_invoice_no_job_and_no_hook(): void
    {
        $payer = $this->people->person();
        $counts = fn (): array => [$this->stored(Invoice::class)->count(), $this->stored(Payment::class)->count(), DB::table('jobs')->count(), DB::table('hook_outbox')->count()];
        $before = $counts();

        try {
            DB::transaction(function () use ($payer): void {
                $invoice = $this->ledgerRows->invoice($payer, [600]);
                $this->ledgerRows->pay($invoice, 200);
                throw new \RuntimeException('The change around it failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, $counts());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
    }

    public function test_an_invoice_raised_and_not_paid_sends_invoice_raised_once_and_a_paid_one_none(): void
    {
        $unpaid = $this->ledgerRows->invoice(amounts: [1250], dueInDays: 10);
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($unpaid->public_id), 'One job, pushed with the invoice.');
        $this->runNotice(LedgerNotices::INVOICE_RAISED, $unpaid->public_id);
        $this->assertCount(1, $this->notifier->sent);
        $sent = $this->notifier->sent[0];
        $this->assertSame(['invoice.raised', 'invoice.raised.'.$unpaid->public_id, substr($unpaid->public_id, 0, 8), '12.50 USD', $this->ledgerRows->day(10)], [$sent['key'], $sent['origin'], $sent['target']->parameters['reference'], $sent['target']->parameters['amount'], $sent['target']->parameters['dueOn']]);

        $paid = DB::transaction(function (): Invoice {
            $invoice = $this->ledgerRows->invoice(amounts: [700]);
            $this->ledgerRows->pay($invoice);

            return $invoice;
        });
        $this->runNotice(LedgerNotices::INVOICE_RAISED, $paid->public_id);
        $this->assertCount(1, $this->notifier->sent, 'An invoice paid in the transaction that raised it tells nothing of being raised.');
        $payment = $this->stored(Payment::class)->whereIn('id', $this->stored(PaymentAllocation::class)->select('payment_id')->whereIn('invoice_line_id', $this->stored(InvoiceLine::class)->select('id')->where('invoice_id', $paid->id)))->sole();
        $this->assertSame([LedgerNotices::PAYMENT_RECEIVED], $this->noticesQueued($payment->public_id));
        $this->runNotice(LedgerNotices::PAYMENT_RECEIVED, $payment->public_id);
        $this->assertSame('payment.received', $this->notifier->sent[1]['key']);
    }

    public function test_an_imports_rows_announce_nothing_run_no_handler_and_send_nothing(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::MembershipTerm);
        $payer = $this->people->person();
        $line = new PricedLine(new DueItem(InvoiceLineKind::MembershipTerm, 'SampleMembership000000b', 'A term', $this->ledgerRows->money(3000)));
        $jobs = DB::table('jobs')->count();
        $hooks = DB::table('hook_outbox')->count();

        $this->actors->actAs(self::importActor());
        $invoice = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0), originKey: 'import.invoice.'.$payer->public_id));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $payment = $this->ledger()->bringPayment(new NewPayment($payer, $this->ledgerRows->money(3000), LedgerPaymentMethod::Provider, 'import.payment.'.$payer->public_id, $this->ledgerRows->day(0), $this->linesOf($invoice)));
        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertRefused(fn (): Invoice|Refusal => $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0))), 'An import run writes through its own writer alone.');
        $this->actors->actAs(FakeActorContext::person());

        $this->assertTrue($invoice->brought_by_import);
        $this->assertTrue($payment->brought_by_import);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'The import\'s payment pays its line.');
        $this->assertSame([], $handler->paid);
        $this->assertSame([$jobs, $hooks], [DB::table('jobs')->count(), DB::table('hook_outbox')->count()]);
        $this->assertRefused(fn (): Invoice|Refusal => $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0))), 'Nobody else writes a row as the import\'s.');
    }

    public function test_a_merge_moves_the_payers_rows_to_the_person_kept_and_nothing_else(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $admin = $this->people->person();
        $invoice = $this->ledgerRows->invoice($merged, [1000]);
        $payment = $this->ledgerRows->pay($invoice, 1200);
        $this->ledgerRows->invoice($kept, [300]);
        $order = $this->ledger()->orderPayout($merged, $this->ledgerRows->money(100), LedgerOutsideMethod::Cash, null, $admin);
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $amounts = fn (): array => [$this->stored(Invoice::class)->whereKey($invoice->id)->sole()->only(['due_on', 'currency']), $this->stored(Invoice::class)->whereKey($invoice->id)->sole()->raised_at->format('Y-m-d H:i:s.u'), $this->stored(Payment::class)->whereKey($payment->id)->sole()->only(['amount', 'received_on', 'reference'])];
        $before = $amounts();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        foreach (['invoices' => 'payer_person_id', 'payments' => 'payer_person_id', 'credits' => 'payer_person_id', 'credit_payout_orders' => 'payer_person_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, $merged->id)->count(), "No row of {$table} names the person merged away.");
        }
        $this->assertSame($before, $amounts(), 'No amount, day or reference moved.');
        $balance = $this->app->make(LedgerReader::class)->balance($kept);
        $this->assertSame([300, 200], [$balance->owed->amount, $balance->inCredit->amount], 'The kept person owes and holds what the two did together.');
        $this->assertSame($admin->id, $this->stored(CreditPayoutOrder::class)->whereKey($order->id)->sole()->ordered_by_person_id);
        $this->assertSame(1, DB::table('audit_entries')->where('record_kind', 'invoice')->where('record_public_id', $invoice->public_id)->where('action', 'updated')->count(), 'The move is recorded like any other change.');
    }

    public function test_overdue_follows_the_clock_and_is_never_stored(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [500], dueInDays: 3);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertFalse($reader->view($invoice)->overdue());

        $this->travel(4)->days();

        $this->assertTrue($reader->view($invoice)->overdue());
        $this->assertSame(500, $reader->balance($this->payerOf($invoice))->overdue->amount);
        $this->ledgerRows->pay($invoice);
        $this->assertFalse($reader->view($invoice)->overdue());
    }

    public function test_a_refund_gives_back_each_tax_with_the_amount_it_belonged_to(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [1000], taxes: [0 => [['State tax', 60000, 60], ['County tax', 15000, 15]]]);
        $payment = $this->ledgerRows->pay($invoice);
        [$line] = $this->linesOf($invoice);

        $refund = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Half back.', [new RefundPart($line, 538)]));

        $this->assertInstanceOf(Refund::class, $refund);
        $parts = $this->stored(RefundLine::class)->where('refund_id', $refund->id)->orderBy('id')->get()->map(fn (RefundLine $part): array => [$part->invoice_line_tax_id === null ? 'price' : $this->stored(InvoiceLineTax::class)->whereKey($part->invoice_line_tax_id)->sole()->name, $part->amount])->all();
        $this->assertSame([['State tax', 30], ['County tax', 8], ['price', 500]], $parts, 'Each tax its share, rounded half up; the price the rest.');
        $this->assertSame(1, $this->hooksAbout('payment.refunded', 'refundId', $refund->public_id));
        $this->assertSame([LedgerNotices::REFUND_MADE], $this->noticesQueued($refund->public_id));
    }

    public function test_an_amount_in_another_currency_is_refused_and_writes_nothing(): void
    {
        $payer = $this->people->person();
        $line = new PricedLine(new DueItem(InvoiceLineKind::Fee, $payer->public_id, 'A fee', new Money(800, 'EUR')));

        $refused = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::ByHand, [$line], $this->ledgerRows->day(0)));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::CurrencyRefused, $refused->code);
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
    }

    public function test_an_outside_payment_pays_an_invoice_with_a_line_that_gives_back(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [3000, -1200]);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(1800, $reader->view($invoice)->owed());

        $payment = $this->ledger()->recordOutsidePayment($invoice, $this->ledgerRows->money(1800), LedgerOutsideMethod::Cash, $this->ledgerRows->day(0), null, null);

        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertSame(0, $reader->view($invoice)->owed());
        $this->assertSame(LedgerInvoiceState::Paid, $reader->view($invoice)->state());
        $this->assertSame(1800, (int) $this->stored(PaymentAllocation::class)->where('payment_id', $payment->id)->sum('amount'));
    }

    public function test_an_outside_payment_pays_an_invoice_with_a_line_priced_at_nothing(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [2000, 0]);

        $payment = $this->ledger()->recordOutsidePayment($invoice, $this->ledgerRows->money(2000), LedgerOutsideMethod::Check, $this->ledgerRows->day(0), null, null);

        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame(0, $this->stored(Credit::class)->where('from_payment_id', $payment->id)->count());
    }

    public function test_a_term_discounted_to_nothing_is_paid_in_full_as_it_is_raised_and_runs_its_handler(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::MembershipTerm);
        $payer = $this->people->person();
        $term = new PricedLine(new DueItem(InvoiceLineKind::MembershipTerm, 'SampleMembership000000c', 'A term', $this->ledgerRows->money(5000)), [new PriceAdjustment($this->ledgerRows->money(-5000), 'A code for the whole price.', 'sampleRule')]);

        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$term], $this->ledgerRows->day(0)));

        $this->assertInstanceOf(Invoice::class, $invoice);
        [$line] = $this->linesOf($invoice);
        $this->assertCount(1, $handler->paid);
        $this->assertSame([$line->id, null], [$handler->lines()[0]->line->id, $handler->lines()[0]->payment]);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(LedgerLineState::Paid, $reader->figures([$line->id])[$line->id]->state());
        $this->assertSame(LedgerInvoiceState::Paid, $reader->view($invoice)->state());
        $this->assertSame([], $this->noticesQueued($invoice->public_id), 'Nothing is owed, so the payer is not told to pay.');
    }

    /**
     * Writes on a line of 5000, given in one order: each test makes them in that order and then in the
     * other, and expects where the line stands, how often its handler ran and what the payer holds in
     * credit, the same both times.
     *
     * @return array<string, array{0: list<array{0: string, 1: int}>, 1: LedgerLineState, 2: int, 3: int}>
     */
    public static function writesOnALine(): array
    {
        return [
            'paid 3000 and the rest waived' => [[['pay', 3000], ['waive', 2000]], LedgerLineState::Paid, 1, 0],
            'paid 3000 and the rest voided' => [[['pay', 3000], ['void', 2000]], LedgerLineState::Paid, 1, 0],
            'voided 3000 and the rest waived' => [[['void', 3000], ['waive', 2000]], LedgerLineState::Paid, 1, 0],
            'paid 3000 and voided whole' => [[['pay', 3000], ['void', 5000]], LedgerLineState::Void, 0, 3000],
            'waived 1000, paid 1000 and voided 3000' => [[['waive', 1000], ['pay', 1000], ['void', 3000]], LedgerLineState::Paid, 1, 0],
        ];
    }

    /**
     * @param  list<array{0: string, 1: int}>  $writes  The writes, each its kind and its amount.
     */
    #[DataProvider('writesOnALine')]
    public function test_a_line_is_paid_in_full_or_void_by_its_rows_whatever_their_order(array $writes, LedgerLineState $state, int $handled, int $inCredit): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::MembershipTerm);
        $reader = $this->app->make(LedgerReader::class);
        foreach (['in order' => $writes, 'the other way round' => array_reverse($writes)] as $order => $made) {
            $ran = count($handler->paid);
            $invoice = $this->ledgerRows->invoice(amounts: [5000], kind: InvoiceLineKind::MembershipTerm, forId: 'SampleMembership000000d');
            [$line] = $this->linesOf($invoice);
            foreach ($made as [$write, $amount]) {
                $answer = match ($write) {
                    'pay' => $this->ledgerRows->pay($invoice, $amount),
                    'waive' => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentKind::Waive, $amount, 'Forgiven.', null),
                    'void' => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentKind::Void, $amount, 'Taken back.', null),
                    default => throw new \LogicException("No such write: {$write}."),
                };
                $this->assertNotInstanceOf(Refusal::class, $answer, "{$write} {$amount}, {$order}");
            }
            $figures = $reader->figures([$line->id])[$line->id];
            $this->assertSame(
                ['state' => $state, 'owed' => 0, 'handled' => $handled, 'inCredit' => $inCredit],
                ['state' => $figures->state(), 'owed' => $figures->owed(), 'handled' => count($handler->paid) - $ran, 'inCredit' => $reader->balance($this->payerOf($invoice))->inCredit->amount],
                $order,
            );
        }
    }

    public function test_a_term_waived_whole_is_given_free_and_runs_its_handler(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::MembershipTerm);
        $invoice = $this->ledgerRows->invoice(amounts: [5000], kind: InvoiceLineKind::MembershipTerm, forId: 'SampleMembership000000e');
        [$line] = $this->linesOf($invoice);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentKind::Waive, 5000, 'Given free.', null));

        $reader = $this->app->make(LedgerReader::class);
        $this->assertCount(1, $handler->paid);
        $this->assertNull($handler->lines()[0]->payment);
        $this->assertSame(LedgerLineState::Paid, $reader->figures([$line->id])[$line->id]->state());
        $this->assertSame(LedgerInvoiceState::Paid, $reader->view($invoice)->state());
        $this->assertSame([], $reader->openLinesFor(InvoiceLineKind::MembershipTerm, 'SampleMembership000000e'));
    }

    public function test_a_line_voided_whole_after_its_handler_ran_gives_its_money_back_as_credit_and_undoes_nothing(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::MembershipTerm);
        $invoice = $this->ledgerRows->invoice(amounts: [5000], kind: InvoiceLineKind::MembershipTerm, forId: 'SampleMembership000000f');
        [$line] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice);
        $this->assertCount(1, $handler->paid);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentKind::Void, 5000, 'Taken back.', null));

        $reader = $this->app->make(LedgerReader::class);
        $this->assertCount(1, $handler->paid, 'Nothing it did is undone, and it does not run again.');
        $this->assertSame(LedgerLineState::Void, $reader->figures([$line->id])[$line->id]->state());
        $this->assertSame(LedgerInvoiceState::Void, $reader->view($invoice)->state());
        $given = $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sole();
        $this->assertSame([5000, $payment->id], [$given->amount, $given->from_payment_id]);
        $this->assertSame(5000, $reader->balance($this->payerOf($invoice))->inCredit->amount);
        $refused = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Given back twice.', [new RefundPart($line, 1)]));
        $this->assertInstanceOf(Refusal::class, $refused, 'What came back as credit is not given back a second time by a refund.');
        $this->assertSame(RefusalCode::RefundTooLarge, $refused->code);
    }

    public function test_a_plan_change_voided_whole_owes_nothing_and_gives_back_its_credit_line(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [-1200, 3000]);
        [$givesBack, $charge] = $this->linesOf($invoice);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(1800, $reader->view($invoice)->owed());

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $charge, LedgerAdjustmentKind::Void, 3000, 'The change was a mistake.', null));

        $this->assertSame(0, $reader->view($invoice)->owed());
        $this->assertSame(LedgerInvoiceState::Void, $reader->view($invoice)->state());
        $given = $this->stored(Credit::class)->where('given_back_of_line_id', $charge->id)->sole();
        $this->assertSame([1200, $givesBack->id, null], [$given->amount, $given->from_line_id, $given->from_payment_id]);
        $this->assertSame(1200, $reader->balance($this->payerOf($invoice))->inCredit->amount);
    }

    public function test_a_line_paid_from_credit_and_voided_gives_the_credit_back(): void
    {
        $payer = $this->people->person();
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(1000), 'Goodwill.'));
        $invoice = $this->ledgerRows->invoice($payer, [1000]);
        $this->assertSame(1000, $this->ledger()->spendCredit($invoice));
        [$line] = $this->linesOf($invoice);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(0, $reader->balance($payer)->inCredit->amount);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentKind::Void, 1000, 'Taken back.', null));

        $this->assertSame([0, 1000], [$reader->balance($payer)->owed->amount, $reader->balance($payer)->inCredit->amount]);
        $this->assertSame(1, $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->count());
    }

    public function test_an_amount_waived_whose_handler_throws_writes_nothing(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::ServiceTerm);
        $handler->throws = true;
        $invoice = $this->ledgerRows->invoice(amounts: [900], kind: InvoiceLineKind::ServiceTerm, forId: 'SampleHolding000000000c');
        [$line] = $this->linesOf($invoice);

        try {
            $this->ledger()->adjust($invoice, $line, LedgerAdjustmentKind::Waive, 900, 'Forgiven.', null);
            $this->fail('The failure is thrown: nothing was received to keep.');
        } catch (PaidLineHandlerFailed) {
        }

        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->count());
        $this->assertSame(900, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_an_invoice_whose_charge_is_ordered_with_it_does_not_tell_the_payer_to_pay(): void
    {
        $payer = $this->people->person();
        $line = new PricedLine(new DueItem(InvoiceLineKind::MembershipTerm, 'SampleMembership000000g', 'A term', $this->ledgerRows->money(5000)));

        $charged = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0), chargeOrdered: true));
        $told = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0)));

        $this->assertInstanceOf(Invoice::class, $charged);
        $this->assertInstanceOf(Invoice::class, $told);
        $this->assertSame([], $this->noticesQueued($charged->public_id));
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($told->public_id));
    }

    public function test_a_write_for_a_payer_merged_away_writes_nothing_and_answers_not_found(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $invoice = $this->ledgerRows->invoice($merged, [1000]);
        $line = new PricedLine(new DueItem(InvoiceLineKind::Fee, $merged->public_id, 'A fee', $this->ledgerRows->money(800)));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $counts = fn (): array => [$this->stored(Invoice::class)->count(), $this->stored(Payment::class)->count(), $this->stored(Credit::class)->count(), $this->stored(CreditPayoutOrder::class)->count()];
        $before = $counts();

        $answers = [
            $this->ledger()->raise(new NewInvoice($merged, LedgerInvoiceKind::ByHand, [$line], $this->ledgerRows->day(0))),
            $this->ledger()->recordPayment(new NewPayment($merged, $this->ledgerRows->money(1000), LedgerPaymentMethod::Provider, 'charge.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->linesOf($invoice))),
            $this->ledger()->giveCredit($merged, $this->ledgerRows->money(100), 'Goodwill.'),
            $this->ledger()->orderPayout($merged, $this->ledgerRows->money(100), LedgerOutsideMethod::Cash, null, $kept),
        ];

        foreach ($answers as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::NotFound, $answer->code);
        }
        $this->assertSame($before, $counts());
        foreach (['invoices', 'payments', 'credits', 'credit_payout_orders'] as $table) {
            $this->assertSame(0, DB::table($table)->where('payer_person_id', $merged->id)->count(), "No row of {$table} names the person merged away.");
        }
    }

    public function test_a_brought_invoice_is_dated_when_its_source_raised_it_and_is_brought_once(): void
    {
        $payer = $this->people->person();
        $line = new PricedLine(new DueItem(InvoiceLineKind::MembershipTerm, 'SampleMembership000000h', 'A term', $this->ledgerRows->money(3000)));
        $raisedAt = (new \DateTimeImmutable('@'.now()->getTimestamp()))->modify('-400 days');
        $origin = 'import.invoice.dated.'.$payer->public_id;

        $this->actors->actAs(self::importActor());
        $first = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(-400), originKey: $origin, raisedAt: $raisedAt));
        $second = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(-400), originKey: $origin, raisedAt: $raisedAt));
        $this->assertRefused(fn (): Invoice|Refusal => $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(-400), raisedAt: $raisedAt)), 'An invoice brought without the import\'s reference could be brought twice.');
        $this->actors->actAs(FakeActorContext::person());

        $this->assertInstanceOf(Invoice::class, $first);
        $this->assertInstanceOf(Invoice::class, $second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
        $this->assertSame($raisedAt->getTimestamp(), $this->stored(Invoice::class)->whereKey($first->id)->sole()->raised_at->getTimestamp());
        $this->assertRefused(fn (): Invoice|Refusal => $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceKind::ByHand, [$line], $this->ledgerRows->day(0), raisedAt: $raisedAt)), 'Only an invoice an import brings is dated at a source.');
    }

    public function test_an_origin_key_does_not_answer_another_payers_invoice(): void
    {
        $first = $this->people->person();
        $second = $this->people->person();
        $origin = 'renewal.changed-payer.'.$first->public_id;
        $line = new PricedLine(new DueItem(InvoiceLineKind::MembershipTerm, 'SampleMembership000000i', 'A term', $this->ledgerRows->money(3000)));
        $this->assertInstanceOf(Invoice::class, $this->ledger()->raise(new NewInvoice($first, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0), originKey: $origin)));

        $this->assertRefused(fn (): Invoice|Refusal => $this->ledger()->raise(new NewInvoice($second, LedgerInvoiceKind::Renewal, [$line], $this->ledgerRows->day(0), originKey: $origin)), 'The first payer\'s invoice is not handed to the second to charge.');

        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $second->id)->count());
    }

    public function test_the_imports_payment_never_pays_a_line_raised_here(): void
    {
        $handler = $this->handlerOf(InvoiceLineKind::MembershipTerm);
        $invoice = $this->ledgerRows->invoice(amounts: [5000], kind: InvoiceLineKind::MembershipTerm, forId: 'SampleMembership000000j');
        $payer = $this->payerOf($invoice);

        $this->actors->actAs(self::importActor());
        $this->assertRefused(fn (): Payment|Refusal => $this->ledger()->bringPayment(new NewPayment($payer, $this->ledgerRows->money(5000), LedgerPaymentMethod::Provider, 'import.payment.here.'.$payer->public_id, $this->ledgerRows->day(0), $this->linesOf($invoice))), 'A line raised here is paid in full with its handler.');
        $this->actors->actAs(FakeActorContext::person());

        $this->assertSame(0, $this->stored(Payment::class)->where('payer_person_id', $payer->id)->count());
        $this->assertSame(5000, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame([], $handler->paid);
    }

    public function test_a_merges_move_saves_the_one_column_it_moves_and_nothing_else(): void
    {
        $payer = $this->people->person();
        $other = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1000]);
        $stored = fn (): Invoice => $this->stored(Invoice::class)->whereKey($invoice->id)->sole();

        $dirtyDay = $stored();
        $dirtyDay->setAttribute('due_on', $this->ledgerRows->day(30));
        $this->assertRefused(static function () use ($dirtyDay, $other): void {
            DB::transaction(static function () use ($dirtyDay, $other): void {
                $dirtyDay->movePersonReference('payer_person_id', $other->id);
            });
        }, 'A move with a day changed beside it is refused.');
        $dirtyPerson = $stored();
        $dirtyPerson->setAttribute('raised_by_person_id', $other->id);
        $this->assertRefused(static function () use ($dirtyPerson, $other): void {
            DB::transaction(static function () use ($dirtyPerson, $other): void {
                $dirtyPerson->movePersonReference('payer_person_id', $other->id);
            });
        }, 'A move with a second person column changed beside it is refused.');

        $this->assertSame([$payer->id, null, $invoice->due_on], [$stored()->payer_person_id, $stored()->raised_by_person_id, $stored()->due_on]);
    }

    public function test_a_payment_recorded_awaiting_a_decision_pays_nothing_and_is_recorded_once(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [900]);
        $payer = $this->payerOf($invoice);
        $reference = 'charge.awaiting.'.$payer->public_id;
        $payment = new NewPayment($payer, $this->ledgerRows->money(900), LedgerPaymentMethod::Provider, $reference, $this->ledgerRows->day(0), $this->linesOf($invoice));

        $first = $this->ledger()->recordAwaitingDecision($payment);
        $again = $this->ledger()->recordAwaitingDecision($payment);

        $this->assertInstanceOf(Payment::class, $first);
        $this->assertInstanceOf(Payment::class, $again);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $reference)->count());
        $this->assertSame(0, $this->stored(PaymentAllocation::class)->where('payment_id', $first->id)->count());
        $credit = $this->stored(Credit::class)->where('from_payment_id', $first->id)->sole();
        $this->assertSame([900, true], [$credit->amount, $credit->awaiting_decision]);
        $this->assertSame(900, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame(1, $this->hooksAbout('payment.succeeded', 'paymentId', $first->public_id));

        $paidReference = 'charge.paid-first.'.$payer->public_id;
        $paid = $this->ledgerRows->pay($invoice, 900, $paidReference);
        $rows = fn (): array => [$this->stored(Payment::class)->count(), $this->stored(Credit::class)->count(), $this->stored(PaymentAllocation::class)->count()];
        $before = $rows();
        $answer = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money(900), LedgerPaymentMethod::Provider, $paidReference, $this->ledgerRows->day(0), []));
        $this->assertInstanceOf(Payment::class, $answer);
        $this->assertSame($paid->id, $answer->id);
        $this->assertSame($before, $rows());
    }

    public function test_a_line_refunded_in_three_parts_gives_back_its_tax_to_the_minor_unit(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [10000], taxes: [0 => [['Sales tax', 70000, 700]]]);
        $payment = $this->ledgerRows->pay($invoice);
        [$line] = $this->linesOf($invoice);

        $parts = [];
        foreach ([3567, 3567, 3566] as $amount) {
            $refund = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'A part back.', [new RefundPart($line, $amount)]));
            $this->assertInstanceOf(Refund::class, $refund);
            $rows = $this->stored(RefundLine::class)->where('refund_id', $refund->id)->get();
            $parts[] = [(int) $rows->whereNotNull('invoice_line_tax_id')->sum('amount'), (int) $rows->whereNull('invoice_line_tax_id')->sum('amount')];
        }

        $this->assertSame([[233, 3334], [234, 3333], [233, 3333]], $parts, 'Each tax its share of all given back so far, less what went before.');
    }

    public function test_a_payout_order_lapses_after_the_settings_days(): void
    {
        $payer = $this->people->person();
        $admin = $this->people->person();
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(1000), 'Goodwill.'));
        $inTime = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(300), LedgerOutsideMethod::Check, null, $admin);
        $this->travel(1)->days();
        $late = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(300), LedgerOutsideMethod::Check, null, $admin);
        $this->assertInstanceOf(CreditPayoutOrder::class, $inTime);
        $this->assertInstanceOf(CreditPayoutOrder::class, $late);

        $this->travel(LedgerSettings::DEFAULT_PAYOUT_ORDER_DAYS)->days();

        $lapsed = $this->ledger()->confirmPayout($inTime, $admin);
        $this->assertInstanceOf(Refusal::class, $lapsed);
        $this->assertSame(RefusalCode::PayoutOrderLapsed, $lapsed->code);
        $this->assertInstanceOf(CreditPayout::class, $this->ledger()->confirmPayout($late, $admin), 'An order of exactly the setting\'s days is still confirmed.');
        $this->assertSame(0, $this->stored(CreditPayout::class)->where('credit_payout_order_id', $inTime->id)->count());
        $this->assertSame(700, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount);

        $this->settings->set(LedgerSettings::PAYOUT_ORDER_DAYS, 60);
        $this->assertInstanceOf(CreditPayout::class, $this->ledger()->confirmPayout($inTime, $admin), 'The age is worked out when asked, by the setting as it stands.');
    }

    public function test_the_open_lines_for_a_thing_are_those_still_owing(): void
    {
        $paid = $this->ledgerRows->invoice(amounts: [400], kind: InvoiceLineKind::ServiceTerm, forId: 'SampleHolding000000000b');
        $this->ledgerRows->pay($paid);
        $open = $this->ledgerRows->invoice(amounts: [400], kind: InvoiceLineKind::ServiceTerm, forId: 'SampleHolding000000000b');

        $lines = $this->app->make(LedgerReader::class)->openLinesFor(InvoiceLineKind::ServiceTerm, 'SampleHolding000000000b');

        $this->assertSame([$this->linesOf($open)[0]->id], array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
    }

    /**
     * A handler that keeps what it is handed, registered for a kind of line.
     *
     * @param  InvoiceLineKind  $kind  The kind.
     */
    private function handlerOf(InvoiceLineKind $kind): RecordingPaidLineHandler
    {
        $handler = new RecordingPaidLineHandler;
        $this->app->make(PaidLineHandlers::class)->register($kind, static fn (): RecordingPaidLineHandler => $handler);

        return $handler;
    }

    /**
     * An invoice's lines, in their order.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return list<InvoiceLine>
     */
    private function linesOf(Invoice $invoice): array
    {
        return $this->app->make(LedgerReader::class)->linesOf($invoice);
    }

    /**
     * An invoice's payer.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function payerOf(Invoice $invoice): Person
    {
        return $this->app->make(LedgerReader::class)->view($invoice)->payer;
    }

    /**
     * That something throws as a refusal of the ledger's rules does.
     *
     * @param  \Closure(): mixed  $act  The act.
     * @param  string  $message  What it shows.
     */
    private function assertRefused(\Closure $act, string $message): void
    {
        try {
            $act();
        } catch (AuditPathViolation|\LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($message);
    }
}
