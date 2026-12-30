<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerLineState;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentVoid;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Services\Imports\MoneyImport;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Api\PageRequest;
use App\Support\Audit\Actor;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PaidLineShare;
use App\Support\Ledger\PaidShare;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * What a void gives back and what a refund then may take, in whole minor units worked by hand, over one payment, two
 * payments and a refund (PAY-5, PAY-10, PAY-13, PAY-69).
 */
final class LedgerGivingBackTest extends LedgerTestCase
{
    public function test_a_void_of_part_after_a_payment_gives_the_difference_back_and_runs_no_second_handler(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::MembershipTerm);
        $invoice = $this->ledgerRows->invoice(amounts: [5000], type: InvoiceLineType::MembershipTerm, forId: 'SampleMembership00000ga');
        [$line] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 5000);
        $this->assertCount(1, $handler->paid);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2000, 'Part taken back.', ActedBy::system()));

        $reader = $this->app->make(LedgerReader::class);
        $figures = $reader->figures([$line->id])[$line->id];
        $this->assertSame([LedgerLineState::Paid, 3000, 0], [$figures->state(), $figures->paid, $figures->owed()], 'It stands at 3000, all of it paid.');
        $this->assertSame([[2000, $payment->id, null]], $this->givenBack($line));
        $this->assertCount(1, $handler->paid, 'It was paid in full before the void and is still: no second run.');
        $this->assertRefundRefused($payment, $line, 3001);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'The rest back.', [new RefundPart($line, 3000)])));
    }

    public function test_a_void_of_the_whole_line_after_a_refund_gives_back_what_the_refund_left(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [5000]);
        [$line] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 5000);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part back.', [new RefundPart($line, 300)])));

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 5000, 'Taken back.', ActedBy::system()));

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([[4700, $payment->id, null]], $this->givenBack($line), '5000 paid, 300 refunded: 4700 comes back, not 5000.');
        $this->assertSame(LedgerLineState::Void, $reader->figures([$line->id])[$line->id]->state());
        $this->assertSame(4700, $reader->balance($this->payerOf($invoice))->inCredit->amount);
        $this->assertRefundRefused($payment, $line, 1);
    }

    public function test_a_void_over_two_payments_gives_back_the_newest_first(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [5000]);
        [$line] = $this->linesOf($invoice);
        $first = $this->ledgerRows->pay($invoice, 3000);
        $second = $this->ledgerRows->pay($invoice, 2000);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 4000, 'Most taken back.', ActedBy::system()));

        $this->assertSame([[2000, $second->id, null], [2000, $first->id, null]], $this->givenBack($line), 'It stands at 1000: 4000 back, all 2000 of the second, then 2000 of the first.');
        $this->assertSame(1000, $this->app->make(LedgerReader::class)->figures([$line->id])[$line->id]->paid);
        $this->assertRefundRefused($second, $line, 1);
        $this->assertRefundRefused($first, $line, 1001);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($first, 'refund.'.$this->unknownId()->value, 'The rest back.', [new RefundPart($line, 1000)])));
    }

    public function test_a_handler_runs_for_a_line_paid_in_full_by_credit_spent(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::MembershipTerm);
        $payer = $this->people->person();
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(5000), 'Goodwill.'));
        $invoice = $this->ledgerRows->invoice($payer, [5000], type: InvoiceLineType::MembershipTerm, forId: 'SampleMembership00000gb');

        $this->assertSame(5000, $this->ledger()->spendCredit($invoice));

        $this->assertCount(1, $handler->paid);
        $this->assertSame([$this->linesOf($invoice)[0]->id, null], [$handler->lines()[0]->line->id, $handler->lines()[0]->payment]);
    }

    public function test_a_line_paid_by_credit_and_voided_whole_is_given_back_whole_beside_another_payers_voided_payment(): void
    {
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import');
        $other = $this->people->person();
        $source = $this->unknownId()->value;
        $key = MoneyImport::invoiceKey($source, 'inv-'.$this->unknownId()->value);
        $brought = $this->actors->actingAs($import, fn (): Invoice|Refusal => $this->ledger()->bringInvoice(new NewInvoice($other, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $key, 'Membership term', $this->ledgerRows->money(5000))),
        ], $this->ledgerRows->day(-30), originKey: $key)));
        $this->assertInstanceOf(Invoice::class, $brought);
        $payment = $this->actors->actingAs($import, fn (): Payment|Refusal => $this->ledger()->bringPayment(new NewPayment($other, $this->ledgerRows->money(5000), LedgerPaymentMethod::Plugin, MoneyImport::paymentKey($source, 'pay-'.$this->unknownId()->value), $this->ledgerRows->day(-29), $this->linesOf($brought))));
        $this->assertInstanceOf(Payment::class, $payment);
        $this->assertInstanceOf(PaymentVoid::class, $this->actors->actingAs($import, fn (): PaymentVoid|Refusal => $this->ledger()->voidBroughtPayment($payment, MoneyImport::DELETED)));
        $payer = $this->people->person();
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(5000), 'Goodwill.'));
        $invoice = $this->ledgerRows->invoice($payer, [5000]);
        [$line] = $this->linesOf($invoice);
        $this->assertSame(5000, $this->ledger()->spendCredit($invoice));

        $void = $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 5000, 'Taken back.', ActedBy::system());

        $this->assertInstanceOf(InvoiceAdjustment::class, $void);
        $given = $this->app->make(LedgerReader::class)->givenBackWhole([$line->id]);
        $this->assertSame([$line->id], array_keys($given), 'Paid in full by credit before its void, it is given back whole, whatever payment is voided elsewhere.');
        $this->assertSame($void->created_at->getTimestampMs(), $given[$line->id]->getTimestampMs(), 'At the moment of its void.');
    }

    public function test_a_handler_runs_for_a_line_paid_in_full_by_a_line_that_gives_back(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::MembershipTerm);
        $payer = $this->people->person();

        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'Unused days', $this->ledgerRows->money(-1200))),
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, 'SampleMembership00000gc', 'A term', $this->ledgerRows->money(1200))),
        ], $this->ledgerRows->day(0)));

        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertCount(1, $handler->paid);
        $this->assertSame($this->linesOf($invoice)[1]->id, $handler->lines()[0]->line->id);
        $this->assertSame(LedgerInvoiceState::Paid, $this->app->make(LedgerReader::class)->view($invoice)->state());
    }

    public function test_after_a_whole_void_the_invoice_and_the_payment_answer_what_came_back_as_credit(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [5000]);
        [$line] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 5000);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 5000, 'Taken back.', ActedBy::system()));

        $reader = $this->app->make(LedgerReader::class);
        $view = $reader->view($invoice);
        $this->assertSame(0, $view->paid());
        $this->assertSame([[$payment->id, 0]], array_map(static fn (PaidShare $share): array => [$share->payment->id, $share->amount], $view->payments), 'The payment\'s share is what it paid less what came back of it.');
        $paid = $reader->paymentView($payment);
        $this->assertSame([0], array_map(static fn (PaidLineShare $share): int => $share->amount, $paid->paid));
        $this->assertSame(5000, $paid->leftAsCredit(), 'All 5000 is in credit.');
    }

    public function test_after_a_void_of_part_the_invoice_and_the_payment_answer_what_is_left_paid(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [5000, 1000]);
        [$line] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 6500);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2000, 'Part taken back.', ActedBy::system()));

        $reader = $this->app->make(LedgerReader::class);
        $view = $reader->view($invoice);
        $this->assertSame(4000, $view->paid(), '3000 of the first line, 1000 of the second.');
        $this->assertSame([[$payment->id, 4000]], array_map(static fn (PaidShare $share): array => [$share->payment->id, $share->amount], $view->payments));
        $paid = $reader->paymentView($payment);
        $this->assertSame([3000, 1000], array_map(static fn (PaidLineShare $share): int => $share->amount, $paid->paid));
        $this->assertSame(2500, $paid->leftAsCredit(), '500 paid beyond what was owed, and 2000 given back by the void.');
        $this->assertSame(2500, $reader->balance($this->payerOf($invoice))->inCredit->amount);
    }

    public function test_a_void_sent_through_the_operation_answers_the_adjustment_and_the_invoice_and_the_payment_read_the_credit(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $invoice = $this->ledgerRows->invoice(amounts: [5000]);
        [$line] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 5000);
        $body = ['type' => 'void', 'lineId' => $line->public_id, 'amount' => ['amount' => 2000, 'currency' => self::CURRENCY], 'reason' => 'Part taken back.'];

        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', $body, $as)->assertStatus(201)
            ->assertJsonPath('type', 'void')->assertJsonPath('amount.amount', 2000)->assertJsonPath('lineId', $line->public_id);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, null, $as)->assertStatus(200)
            ->assertJsonPath('state', 'paid')->assertJsonPath('owed.amount', 0)->assertJsonPath('paid.amount', 3000)
            ->assertJsonPath('lines.0.adjustments.0.type', 'void')->assertJsonPath('payments.0.amount.amount', 3000);
        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id.'?include=paidLines', headers: $as)->assertStatus(200)
            ->assertJsonPath('included.paidLines.items.0.amount.amount', 3000)->assertJsonPath('leftAsCredit.amount', 2000);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', [...$body, 'amount' => ['amount' => 3001, 'currency' => self::CURRENCY]], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
    }

    public function test_a_line_paid_by_three_payments_each_refunded_whole_gives_back_its_tax_to_the_minor_unit(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [10000], taxes: [0 => [['Sales tax', 70000, 700]]]);
        [$line] = $this->linesOf($invoice);
        $payments = array_map(fn (int $amount): Payment => $this->ledgerRows->pay($invoice, $amount), [3567, 3567, 3566]);

        foreach ([[$payments[0], 3567], [$payments[1], 3567], [$payments[2], 3566]] as [$payment, $amount]) {
            $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'All back.', [new RefundPart($line, $amount)])));
        }

        $rows = $this->stored(RefundLine::class)->where('invoice_line_id', $line->id)->get();
        $this->assertSame(
            ['tax' => 700, 'price' => 10000],
            ApiTestCase::withoutTags(['tax' => (int) $rows->whereNotNull('invoice_line_tax_id')->sum('amount'), 'price' => (int) $rows->whereNull('invoice_line_tax_id')->sum('amount')]),
            'The tax of 3567 of 10700 is 233; of 7134, 467, so 234 more; of all 10700, 700, so 233 more.',
        );
    }

    public function test_an_invoice_of_only_a_line_that_gives_back_is_paid_and_not_void(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [-1200]);

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(LedgerInvoiceState::Paid, $reader->view($invoice)->state());
        $this->assertSame(1200, $reader->balance($payer)->inCredit->amount);
        $listed = fn (string $state): array => array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/invoices?personId='.$payer->public_id.'&state='.$state, headers: $as)->assertStatus(200)->json('items'));
        $this->assertSame([], $listed('void'));
        $this->assertSame([$invoice->public_id], $listed('paid'));
    }

    public function test_one_payers_invoices_are_worked_out_over_that_payers_lines_alone(): void
    {
        $payer = $this->people->person();
        $mine = $this->ledgerRows->invoice($payer, [700]);
        $this->ledgerRows->invoice(amounts: [900]);
        $reader = $this->app->make(LedgerReader::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = $reader->invoices(new InvoiceFilter(payer: $payer), new PageRequest);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotInstanceOf(Refusal::class, $page);
        $this->assertSame([$mine->id], array_map(static fn (Invoice $invoice): int => $invoice->id, $page->items));
        $listing = array_values(array_filter($queries, static fn (array $query): bool => str_contains((string) $query['query'], 'invoice_lines')));
        $this->assertNotSame([], $listing);
        $payerKeys = array_filter($listing[0]['bindings'], static fn (mixed $binding): bool => $binding === $payer->id);
        $this->assertGreaterThanOrEqual(2, count($payerKeys), 'The lines added up are the payer\'s, besides the invoices kept to the payer.');
    }

    /**
     * What came back as credit of a line, newest first: each its amount, the payment and the line that gives
     * back it came from.
     *
     * @param  InvoiceLine  $line  The line voided.
     * @return list<array{0: int, 1: ?int, 2: ?int}>
     */
    private function givenBack(InvoiceLine $line): array
    {
        return array_values($this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->orderBy('id')->get()
            ->map(static fn (Credit $credit): array => [$credit->amount, $credit->from_payment_id, $credit->from_line_id])->all());
    }

    /**
     * That a refund of a payment's pay of a line is refused as too large.
     *
     * @param  Payment  $payment  The payment.
     * @param  InvoiceLine  $line  The line.
     * @param  int  $amount  What it would give back, in minor units.
     */
    private function assertRefundRefused(Payment $payment, InvoiceLine $line, int $amount): void
    {
        $refused = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Too much.', [new RefundPart($line, $amount)]));
        $this->assertInstanceOf(Refusal::class, $refused, "A refund of {$amount} is too large.");
        $this->assertSame(RefusalCode::RefundTooLarge, $refused->code);
    }
}
