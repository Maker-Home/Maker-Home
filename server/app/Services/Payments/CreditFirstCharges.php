<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Ledger\ChargesUnderWay;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Ledger\InvoiceView;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\CreditFirstCharge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A charge of older lines by the payer's saved method, the payer's credit spent first (docs/design.md
 * PAY-16, PAY-32): an older invoice paid by its payer's press, a case's retry and a renewal's charge ordered
 * again. Every charge spends credit by the one rule: under the payer's ledger lock, what they may spend now
 * comes off what the method would be charged ({@see Ledger::creditToApply()}), the one spender spends it on
 * those lines ({@see Ledger::spendCredit()}), and the method is charged what is left; where the credit pays
 * every line, nothing is charged.
 *
 * The lines credit pays are those the charge would charge: of an invoice in the currency the organization
 * charges in, billed here, and for a term that has not ended, as {@see Charger} asks. An order a charge was
 * made for before, under its origin key, or one whose lines a charge not yet settled pays, is answered as the
 * charger answers it, and nothing is spent, so a repeat never spends credit beside a charge on its way.
 */
final readonly class CreditFirstCharges
{
    /**
     * @param  ConnectionResolverInterface  $connections  The caller's transaction, asked of its default connection at each use.
     * @param  Ledger  $ledger  The payer's lock, what comes off, and the spender.
     * @param  LedgerReader  $reader  What each line owes, and the organization's currency.
     * @param  Charger  $charger  Orders the charge of what is left.
     * @param  EndedTerms  $endedTerms  Whether a line's term has ended, which is not paid.
     * @param  ChargesUnderWay  $underWay  Whether a charge not yet settled pays a line already.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Ledger $ledger,
        private LedgerReader $reader,
        private Charger $charger,
        private EndedTerms $endedTerms,
        private ChargesUnderWay $underWay,
    ) {}

    /**
     * What of a payer's credit would come off a charge of some lines now, read without a lock, as a read
     * shows it: the least of what they may spend and what the lines that would be charged owe.
     *
     * @param  Person  $payer  Who pays the lines now.
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return array{credit: int, due: int} What comes off, and what the method would be charged, in minor units.
     */
    public function preview(Person $payer, array $lines): array
    {
        $owed = $this->owedOf($this->chargeable($lines));
        $credit = $this->reader->creditApplied($payer, $owed);

        return ['credit' => $credit, 'due' => $owed - $credit];
    }

    /**
     * What of its payer's credit would come off paying an invoice with the saved method now, and what the
     * method would be charged, as an invoice read alone shows it ({@see preview()}).
     *
     * @param  InvoiceView  $view  The invoice as read.
     * @return array{credit: int, due: int} In minor units.
     */
    public function ofInvoice(InvoiceView $view): array
    {
        return $this->preview($view->payer, $this->reader->linesOf($view->invoice));
    }

    /**
     * What of a payer's credit comes off a charge of some lines, read under the payer's ledger lock, which
     * it takes for the caller's transaction: a caller that takes a row of its own takes this first.
     *
     * @param  Person  $payer  Who pays the lines now.
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return array{credit: int, due: int}|Refusal What comes off, and what the method would be charged, in
     *                                              minor units; a refusal with code `notFound` for a payer
     *                                              merged into another person.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function toApply(Person $payer, array $lines): array|Refusal
    {
        $owed = $this->owedOf($this->chargeable($lines));
        $credit = $this->ledger->creditToApply($payer, $owed);

        return $credit instanceof Refusal ? $credit : ['credit' => $credit, 'due' => $owed - $credit];
    }

    /**
     * Order the charge, the payer's credit spent on its lines first, inside the caller's transaction and
     * under the payer's ledger lock ({@see toApply()}).
     *
     * @param  ChargeOrder  $order  The charge, of the lines' present payer.
     * @return CreditFirstCharge|Refusal What was spent, and the charge of what is left, or none where the
     *                                   credit paid every line; any refusal of {@see Charger::chargeSavedMethod()},
     *                                   or of {@see Ledger::spendCredit()}, with what was spent left to the
     *                                   caller's transaction to undo.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function charge(ChargeOrder $order): CreditFirstCharge|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A charge is ordered inside the transaction of what it is for.');
        }
        if ($this->answersAsItIs($order)) {
            $charge = $this->charger->chargeSavedMethod($order);

            return $charge instanceof Refusal ? $charge : new CreditFirstCharge($charge, 0);
        }
        $figures = $this->toApply($order->payer, $order->lines);
        if ($figures instanceof Refusal) {
            return $figures;
        }
        $spent = $this->spend($this->chargeable($order->lines), $figures['credit']);
        if ($spent instanceof Refusal) {
            return $spent;
        }
        if ($spent > 0 && $this->owedOf($this->chargeable($order->lines)) === 0) {
            // The credit paid every line it would charge: nothing is charged.
            return new CreditFirstCharge(null, $spent);
        }
        $charge = $this->charger->chargeSavedMethod($order);

        return $charge instanceof Refusal ? $charge : new CreditFirstCharge($charge, $spent);
    }

    /**
     * Whether an order is answered as the charger answers it, with nothing spent: a charge was ordered under
     * its origin key before, or a charge not yet settled pays one of its lines.
     *
     * @param  ChargeOrder  $order  The charge.
     */
    public function answersAsItIs(ChargeOrder $order): bool
    {
        return ($order->originKey !== null && Charge::query()->where('origin_key', $order->originKey)->exists()) || $this->underWay->paysAnyOf($order->lines);
    }

    /**
     * Spend up to an amount of the payer's credit on some lines, the invoice of the lowest key first, each
     * invoice's lines in its order.
     *
     * @param  list<InvoiceLine>  $lines  The lines that would be charged.
     * @param  int  $credit  The most to spend, in minor units.
     * @return int|Refusal What was spent, in minor units; any refusal of {@see Ledger::spendCredit()}.
     */
    private function spend(array $lines, int $credit): int|Refusal
    {
        if ($credit <= 0) {
            return 0;
        }
        $byInvoice = [];
        foreach ($lines as $line) {
            $byInvoice[$line->invoice_id][] = $line;
        }
        ksort($byInvoice);
        $spent = 0;
        foreach ($byInvoice as $invoiceKey => $invoiceLines) {
            $most = min($credit - $spent, $this->owedOf($invoiceLines));
            if ($most <= 0) {
                continue;
            }
            $invoice = Invoice::query()->whereKey($invoiceKey)->firstOrFail();
            $paid = $this->ledger->spendCredit($invoice, $most, null, array_map(static fn (InvoiceLine $line): int => $line->id, $invoiceLines));
            if ($paid instanceof Refusal) {
                return $paid;
            }
            $spent += $paid;
        }

        return $spent;
    }

    /**
     * The lines a charge would charge: of an invoice in the currency the organization charges in, billed
     * here, and for a term that has not ended.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return list<InvoiceLine>
     */
    private function chargeable(array $lines): array
    {
        $currency = $this->reader->currency();
        $ended = $this->endedTerms->endedAmong($lines);
        $currencies = Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $lines))->pluck('currency', 'id')->all();

        return array_values(array_filter($lines, fn (InvoiceLine $line): bool => $line->amount > 0 && ($currencies[$line->invoice_id] ?? null) === $currency
            && ! ($ended[$line->id] ?? false) && ! $this->charger->isBilledElsewhere($line)));
    }

    /**
     * What some lines still owe, added up, in minor units.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     */
    private function owedOf(array $lines): int
    {
        if ($lines === []) {
            return 0;
        }
        $owed = 0;
        foreach ($this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines)) as $figures) {
            $owed += max(0, $figures->owed());
        }

        return $owed;
    }
}
