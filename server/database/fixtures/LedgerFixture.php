<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerInvoiceKind;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;

/**
 * Invoices and payments for tests and for sample data (docs/codingStandards.md, Tests), written through
 * the ledger's own writer as an operation would write them, never by writing rows. Every amount is in the
 * organization's currency as its settings give it, and days are counted from today in its time zone. A
 * line is priced at face value here, with the taxes a test gives it: the price quote is the pricing
 * part's, and is not asked. The caller sets who is acting.
 */
final readonly class LedgerFixture
{
    /**
     * @param  Ledger  $ledger  Writes the rows.
     * @param  LedgerReader  $reader  The organization's currency.
     * @param  PersonFixture  $people  Makes the payers.
     * @param  MembershipDays  $days  Today.
     * @param  PublicIdGenerator  $ids  The references of the payments.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PersonFixture $people,
        private MembershipDays $days,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * An invoice raised by the system, one line for each amount, each a fee unless a kind is given.
     *
     * @param  ?Person  $payer  Who pays it; a new adult when null.
     * @param  list<int>  $amounts  Each line's price before tax, in minor units: below nothing for a line that gives back.
     * @param  InvoiceLineKind  $kind  The kind of every line.
     * @param  array<int, list<array{0: string, 1: int, 2: int}>>  $taxes  The taxes of a line, by its place: each its name, its rate in millionths and its amount.
     * @param  int  $dueInDays  The days from today it is due on: below nothing for one already overdue.
     * @param  ?string  $forId  What every line is for; the payer's public id when null.
     *
     * @throws \LogicException When the ledger refuses it.
     */
    public function invoice(?Person $payer = null, array $amounts = [2500], InvoiceLineKind $kind = InvoiceLineKind::Fee, array $taxes = [], int $dueInDays = 0, ?string $forId = null): Invoice
    {
        $payer ??= $this->people->person();
        $lines = [];
        foreach ($amounts as $place => $amount) {
            $lineTaxes = array_map(fn (array $tax): LineTax => new LineTax($tax[0], $tax[1], $this->money($tax[2])), $taxes[$place] ?? []);
            $lines[] = new PricedLine(new DueItem($kind, $forId ?? $payer->public_id, 'Sample line '.($place + 1), $this->money($amount)), [], $lineTaxes);
        }
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceKind::ByHand, $lines, $this->day($dueInDays), reason: 'A sample invoice.'));
        if ($invoice instanceof Refusal) {
            throw new \LogicException("The sample invoice was refused: {$invoice->devMessage}");
        }

        return $invoice;
    }

    /**
     * A payment through a provider of an amount against an invoice, paying its lines that charge something
     * in order.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  ?int  $amount  How much, in minor units; what is owed on it when null.
     * @param  ?string  $reference  The system's reference for it; a new one when null.
     *
     * @throws \LogicException When the ledger refuses it, or its payer is not on file.
     */
    public function pay(Invoice $invoice, ?int $amount = null, ?string $reference = null): Payment
    {
        $payer = $this->reader->view($invoice)->payer;
        $payment = $this->ledger->recordPayment(new NewPayment(
            $payer,
            $this->money($amount ?? $this->reader->view($invoice)->owed()),
            LedgerPaymentMethod::Provider,
            $reference ?? 'charge.'.$this->ids->next()->value,
            $this->day(0),
            array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0)),
            providerId: $this->ids->next()->value,
        ));
        if ($payment instanceof Refusal) {
            throw new \LogicException("The sample payment was refused: {$payment->devMessage}");
        }

        return $payment;
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  In minor units.
     */
    public function money(int $amount): Money
    {
        return new Money($amount, $this->reader->currency());
    }

    /**
     * A day counted from today, `Y-m-d`.
     *
     * @param  int  $days  Days from today: below nothing for one before.
     */
    public function day(int $days): string
    {
        return $this->days->dayOf($this->days->momentOf($this->days->today())->modify(sprintf('%+d days', $days)));
    }
}
