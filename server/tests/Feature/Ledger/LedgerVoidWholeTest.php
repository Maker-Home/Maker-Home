<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerLineState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Refusal;
use Tests\Feature\Payments\PaymentsTestCase;

/**
 * An invoice voided whole (docs/design.md PAY-5, PAY-40, P7): one that only its own lines have paid, a
 * line that gives back among them, ends with every line void and the invoice void, one row of its own for
 * each line, and no credit, no debt and nothing given back; a second void writes nothing; what credit spent
 * paid of a line comes back as credit to spend (PAY-32); and an invoice that a payment or a charge not yet
 * settled pays is refused as `paymentUnderWay`, with nothing written.
 */
final class LedgerVoidWholeTest extends PaymentsTestCase
{
    public function test_an_invoice_its_own_lines_paid_ends_with_every_line_void_and_no_credit_or_debt(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::MembershipTerm);
        $payer = $this->people->person();
        $invoice = $this->changeOfPlan($payer, 1200, 2000);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([LedgerInvoiceState::Open, 0, 800], [$reader->view($invoice)->state(), $reader->view($invoice)->paid(), $reader->view($invoice)->owed()], 'The credit line pays 1200 of the 2000 at once; 800 is owed, and nothing was received, so it is open.');

        $voided = $this->ledger()->voidWhole($invoice, 'The charge for the new plan failed.');

        $this->assertInstanceOf(Invoice::class, $voided);
        $lines = $this->linesOf($invoice);
        $figures = $reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $this->assertSame([LedgerLineState::Void, LedgerLineState::Void], array_map(static fn (InvoiceLine $line): LedgerLineState => $figures[$line->id]->state(), $lines));
        $this->assertSame([0, 0], array_map(static fn (InvoiceLine $line): int => $figures[$line->id]->owed(), $lines));
        $view = $reader->view($invoice);
        $this->assertSame([LedgerInvoiceState::Void, 0], [$view->state(), $view->owed()]);
        $adjustments = $this->stored(InvoiceAdjustment::class)->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->orderBy('invoice_line_id')->get();
        $this->assertSame([[LedgerAdjustmentType::Void, 1200, 'The charge for the new plan failed.'], [LedgerAdjustmentType::Void, 2000, 'The charge for the new plan failed.']], $adjustments->map(static fn (InvoiceAdjustment $row): array => [$row->type, $row->amount, $row->reason])->all());
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'No credit is given back.');
        $balance = $reader->balance($payer);
        $this->assertSame([0, 0], [$balance->owed->amount, $balance->inCredit->amount], 'Nothing is owed and nothing is in credit.');
        $this->assertSame([], $handler->paid, 'No handler runs.');
    }

    public function test_a_second_void_whole_writes_nothing(): void
    {
        $invoice = $this->changeOfPlan($this->people->person(), 1200, 2000);
        $this->assertInstanceOf(Invoice::class, $this->ledger()->voidWhole($invoice, 'First.'));
        $lineKeys = array_map(static fn (InvoiceLine $line): int => $line->id, $this->linesOf($invoice));
        $before = $this->stored(InvoiceAdjustment::class)->whereIn('invoice_line_id', $lineKeys)->count();

        $this->assertInstanceOf(Invoice::class, $this->ledger()->voidWhole($invoice, 'Again.'));

        $this->assertSame([2, 2], [$before, $this->stored(InvoiceAdjustment::class)->whereIn('invoice_line_id', $lineKeys)->count()]);
    }

    public function test_an_invoice_part_paid_by_a_payment_is_refused_and_nothing_is_written(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [2500]);
        $this->ledgerRows->pay($invoice, 1000);

        $this->assertRefusedWithNothingWritten($invoice);
    }

    public function test_an_invoice_part_paid_by_credit_spent_is_voided_and_the_credit_comes_back_to_spend(): void
    {
        $payer = $this->people->person();
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(500), 'Goodwill.'));
        $invoice = $this->ledgerRows->invoice($payer, [2500]);
        $this->assertSame(500, $this->ledger()->spendCredit($invoice));
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(0, $reader->spendableTotal($payer));

        $this->assertInstanceOf(Invoice::class, $this->ledger()->voidWhole($invoice, 'The charge failed.'));

        $view = $reader->view($invoice);
        $this->assertSame([LedgerInvoiceState::Void, 0], [$view->state(), $view->owed()]);
        $back = $this->stored(Credit::class)->where('payer_person_id', $payer->id)->whereNotNull('given_back_of_line_id')->sole();
        $this->assertSame([500, null, null], [$back->amount, $back->from_payment_id, $back->from_line_id], 'The credit spent comes back once, naming the line.');
        $this->assertSame(500, $reader->spendableTotal($payer), 'It is credit to spend again.');
        $this->assertInstanceOf(Invoice::class, $this->ledger()->voidWhole($invoice, 'Again.'));
        $this->assertSame(500, $reader->spendableTotal($payer), 'A second void gives nothing more.');
    }

    public function test_an_invoice_a_charge_not_yet_settled_pays_is_refused(): void
    {
        $payer = $this->people->person();
        $this->savedFake($payer, $this->fakePlugin());
        $invoice = $this->ledgerRows->invoice($payer, [2500]);
        $this->payments->charge($invoice);

        $this->assertRefusedWithNothingWritten($invoice);
    }

    /**
     * Assert that a void whole of the invoice is refused as a payment under way, and writes no row.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function assertRefusedWithNothingWritten(Invoice $invoice): void
    {
        $refused = $this->ledger()->voidWhole($invoice, 'Not allowed.');

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::PaymentUnderWay, $refused->code);
        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $this->linesOf($invoice)))->count());
    }

    /**
     * An invoice of a change of plan: a line that gives back what is left of the old plan, and a line
     * that charges the new one.
     *
     * @param  Person  $payer  Who pays.
     * @param  int  $credit  What the old plan gives back, in minor units.
     * @param  int  $charge  What the new plan charges, in minor units.
     */
    private function changeOfPlan(Person $payer, int $credit, int $charge): Invoice
    {
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'Unused days of the old plan', $this->ledgerRows->money(-$credit))),
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, 'SampleMembership00000vw', 'The new plan for the same days', $this->ledgerRows->money($charge))),
        ], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }
}
