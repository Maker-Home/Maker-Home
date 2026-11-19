<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\PaymentAllocation;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Ledger\PaidLineHandlerFailed;

/**
 * A handler of a line paid in full that throws, on each path but a payment and an amount waived, which the
 * writer's own test drives (docs/design.md PAY-16; decision 11 of the plan): a void of part and a line
 * priced at nothing move no money, so they store nothing and throw; an invoice's lines that give back are
 * kept whole as credit; and credit is left unspent.
 */
final class LedgerHandlerFailuresTest extends LedgerTestCase
{
    public function test_a_void_of_part_whose_handler_throws_stores_nothing_and_throws(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::ClassSeat);
        $invoice = $this->ledgerRows->invoice(amounts: [5000], type: InvoiceLineType::ClassSeat, forId: 'SampleHolding00000000ha');
        [$line] = $this->linesOf($invoice);
        $this->ledgerRows->pay($invoice, 3000);
        $handler->throws = true;

        try {
            $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2000, 'Part taken back.', ActedBy::system());
            $this->fail('The failure is thrown: nothing was received to keep.');
        } catch (PaidLineHandlerFailed) {
        }

        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->count());
        $this->assertSame(0, $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->count());
        $this->assertSame(2000, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_line_priced_at_nothing_whose_handler_throws_raises_nothing_and_throws(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::ClassSeat);
        $handler->throws = true;
        $payer = $this->people->person();

        try {
            $this->ledgerRows->invoice($payer, [0], type: InvoiceLineType::ClassSeat, forId: 'SampleHolding00000000hb');
            $this->fail('The failure is thrown: nothing was received to keep.');
        } catch (PaidLineHandlerFailed) {
        }

        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
    }

    public function test_an_invoice_whose_handler_throws_keeps_its_line_that_gives_back_whole_as_credit(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::ClassSeat);
        $handler->throws = true;
        $payer = $this->people->person();

        $invoice = $this->ledgerRows->invoice($payer, [-1200, 1000], type: InvoiceLineType::ClassSeat, forId: 'SampleHolding00000000hc');

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([1000, 1200], [$reader->view($invoice)->owed(), $reader->balance($payer)->inCredit->amount], 'The 1200 is not spent on the 1000: it is all credit, and the 1000 is owed.');
        $this->assertSame(0, $this->stored(PaymentAllocation::class)->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $this->linesOf($invoice)))->count());
        $this->assertSame([], $handler->paid);
    }

    public function test_credit_spent_on_a_line_whose_handler_throws_is_left_unspent(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::ClassSeat);
        $payer = $this->people->person();
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(1000), 'Goodwill.'));
        $invoice = $this->ledgerRows->invoice($payer, [1000], type: InvoiceLineType::ClassSeat, forId: 'SampleHolding00000000hd');
        $handler->throws = true;

        $this->assertSame(0, $this->ledger()->spendCredit($invoice));

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([1000, 1000], [$reader->view($invoice)->owed(), $reader->balance($payer)->inCredit->amount]);
        $this->assertSame(0, $this->stored(PaymentAllocation::class)->whereNotNull('credit_id')->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $this->linesOf($invoice)))->count());
    }
}
