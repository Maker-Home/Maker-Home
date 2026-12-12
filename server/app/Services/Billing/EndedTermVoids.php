<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Ledger\ChargesUnderWay;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Voids what is left of each term that has ended unpaid (docs/design.md PAY-5, PAY-29, D269): the invoice
 * stays on the ledger, and a void of its own drops what is left of the line, so the member is not asked for
 * the term they were shut out of and comes back by a new term. A line is voided whole, by what is left of
 * it: what was paid of it comes back to whoever paid it as credit, as any void whole gives back, and the
 * line runs no handler, so no part of the term is recorded as paid.
 *
 * Which term has ended is {@see EndedTerms::hasEndedForGood()}'s to decide; this only carries it out. A
 * line that a charge not yet settled pays waits for the charge, and one the ledger refuses (a refund of it
 * on its way, a payer merged) is logged and met again at the next run. A line voided is owed no more, so
 * a second run voids nothing twice.
 */
final readonly class EndedTermVoids
{
    /** How many lines are read at a time. */
    private const int BATCH = 200;

    /** The reason each void carries, which a person reads on the invoice. */
    public const string REASON = 'The term ended before it was paid, so what was left of it is dropped.';

    /**
     * @param  LedgerReader  $reader  The lines that still owe something.
     * @param  Ledger  $ledger  Writes each void.
     * @param  EndedTerms  $endedTerms  Whether a line's term has ended for good.
     * @param  ChargesUnderWay  $charges  Whether a charge on its way pays a line.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private LedgerReader $reader,
        private Ledger $ledger,
        private EndedTerms $endedTerms,
        private ChargesUnderWay $charges,
        private LoggerInterface $log,
    ) {}

    /**
     * Void what is left of every term that has ended for good.
     *
     * @return int How many lines were voided.
     */
    public function voidDue(): int
    {
        $voided = 0;
        $after = 0;
        do {
            $batch = $this->reader->owingLinesAfter([InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm, InvoiceLineType::Donation], $after, self::BATCH);
            foreach ($batch as $line) {
                $after = $line->id;
                $voided += $this->voidIfEnded($line) ? 1 : 0;
            }
        } while (count($batch) === self::BATCH);

        return $voided;
    }

    /**
     * Void what is left of one line, where its term has ended for good and no charge is on its way for it.
     * The line's figures are read again under the locks of its payers, which a payment takes too, so a line
     * a payment paid in full a moment before is left as it is ({@see Ledger::voidWhileOwed()}), and a charge
     * that began meanwhile is asked about again there.
     *
     * @param  InvoiceLine  $line  The line, which still owed something when it was read.
     * @return bool Whether it was voided.
     */
    private function voidIfEnded(InvoiceLine $line): bool
    {
        if (! $this->endedTerms->hasEndedForGood($line) || $this->charges->hasChargeForAny([$line])) {
            return false;
        }
        $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
        $void = $this->ledger->voidWhileOwed($invoice, $line, self::REASON, fn (): bool => $this->noChargeUnderWay($line));
        if ($void === null) {
            return false;
        }
        if ($void instanceof Refusal) {
            $this->log->warning('Ended term not voided', ['invoiceId' => $invoice->public_id, 'lineId' => $line->public_id, 'code' => $void->code->value]);

            return false;
        }
        $this->log->info('Ended term voided', ['invoiceId' => $invoice->public_id, 'lineId' => $line->public_id, 'amount' => $void->amount]);

        return true;
    }

    /**
     * Whether no charge on its way pays a line, asked again under the locks of its payers.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function noChargeUnderWay(InvoiceLine $line): bool
    {
        return ! $this->charges->hasChargeForAny([$line]);
    }
}
