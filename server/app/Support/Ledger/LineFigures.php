<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerLineState;
use App\Services\Ledger\LedgerReader;

/**
 * What a line of an invoice comes to, as the ledger's reader worked it out from the rows (docs/design.md
 * PAY-5, P6): its total with tax, what voids and amounts waived took off it, what was paid of it and given back,
 * what is still owed, and whether it is paid in full or void. Every amount is in minor units of the invoice's
 * currency. The reader is the one place that decides what is owed and whether a line is paid in full or void
 * ({@see LedgerReader}); this value carries what it decided and names the state.
 *
 * A line is paid in full when nothing is owed of it and it was not voided whole: paid, waived, or priced at
 * nothing. It is void when it was voided whole, a line that gives back among them. A refund gives money
 * back and leaves what is owed where it was (R164).
 */
final readonly class LineFigures
{
    /** What voids and amounts waived took off it, together. */
    public int $adjusted;

    /**
     * @param  int  $total  Its price before tax and its taxes: below nothing for a line that gives back.
     * @param  int  $tax  Its taxes, added up.
     * @param  int  $voided  What voids took off it.
     * @param  int  $waived  What was waived of it.
     * @param  int  $paid  What payments, credits and the invoice's lines that give back paid of it, less what
     *                     a void gave back of that as credit.
     * @param  int  $refunded  What refunds gave back of it.
     * @param  int  $charged  What it charges after its voids and amounts waived: nothing for a line that gives back.
     * @param  int  $owed  What is still owed on it.
     * @param  bool  $paidInFull  Whether nothing is owed of it and it was not voided whole.
     * @param  bool  $void  Whether it was voided whole.
     */
    public function __construct(
        public int $total,
        public int $tax,
        public int $voided,
        public int $waived,
        public int $paid,
        public int $refunded,
        private int $charged,
        private int $owed,
        public bool $paidInFull,
        public bool $void,
    ) {
        $this->adjusted = $voided + $waived;
    }

    /**
     * What the line charges after its voids and amounts waived: nothing for a line that gives back.
     */
    public function charged(): int
    {
        return $this->charged;
    }

    /**
     * What is still owed on it.
     */
    public function owed(): int
    {
        return $this->owed;
    }

    /**
     * Where it stands, named from what the reader decided.
     */
    public function state(): LedgerLineState
    {
        return match (true) {
            $this->void => LedgerLineState::Void,
            $this->total < 0 => LedgerLineState::Credit,
            $this->owed > 0 => $this->paid > 0 ? LedgerLineState::PartPaid : LedgerLineState::Open,
            default => LedgerLineState::Paid,
        };
    }
}
