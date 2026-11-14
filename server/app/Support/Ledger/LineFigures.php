<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerLineState;

/**
 * What a line of an invoice comes to, worked out from the ledger's rows (docs/design.md PAY-5, P6): its
 * total with tax, what adjustments took off it, what was paid of it and given back, what is still owed,
 * and where it stands. Every amount is in minor units of the invoice's currency. A refund gives money
 * back and takes the same off what the line charges, so it leaves what is owed where it was (R164).
 */
final readonly class LineFigures
{
    /**
     * @param  int  $total  Its price before tax and its taxes: below nothing for a line that gives back.
     * @param  int  $tax  Its taxes, added up.
     * @param  int  $adjusted  What voids and waivers took off it.
     * @param  int  $paid  What payments, credits and the invoice's lines that give back paid of it.
     * @param  int  $refunded  What refunds gave back of it.
     */
    public function __construct(
        public int $total,
        public int $tax,
        public int $adjusted,
        public int $paid,
        public int $refunded,
    ) {}

    /**
     * What the line charges after its adjustments: nothing for a line that gives back.
     */
    public function charged(): int
    {
        return max(0, $this->total - $this->adjusted);
    }

    /**
     * What is still owed on it.
     */
    public function owed(): int
    {
        return max(0, $this->charged() - $this->paid);
    }

    /**
     * Where it stands.
     */
    public function state(): LedgerLineState
    {
        if ($this->total < 0) {
            return LedgerLineState::Credit;
        }
        if ($this->owed() > 0) {
            return $this->paid > 0 ? LedgerLineState::PartPaid : LedgerLineState::Open;
        }

        return $this->paid > 0 ? LedgerLineState::Paid : LedgerLineState::Void;
    }
}
