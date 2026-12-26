<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Enums\Ledger\LedgerAdjustmentType;
use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\InvoiceAdjustment;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A void, or an amount waived, of part of what a line charges, as the API gives it (PAY-5, P7): a row
 * of its own that names the line, which is never changed.
 */
#[Example(['id' => 'Bs5kD8tL', 'invoiceId' => 'Zr2gY6nB', 'lineId' => 'Ug3wK7bN', 'type' => 'waive', 'reason' => 'Charged twice for the same month.', 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class LedgerAdjustment
{
    /**
     * @param  PublicId  $id  The adjustment's id.
     * @param  PublicId  $invoiceId  The invoice whose line it adjusts.
     * @param  PublicId  $lineId  The line it adjusts.
     * @param  LedgerAdjustmentType  $type  A void, or an amount waived.
     * @param  Money  $amount  How much of what the line charges it took off.
     * @param  string  $reason  Why.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $invoiceId,
        public PublicId $lineId,
        public LedgerAdjustmentType $type,
        public Money $amount,
        public string $reason,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for an adjustment.
     *
     * @param  InvoiceAdjustment  $adjustment  The adjustment.
     * @param  PublicId  $invoiceId  The invoice's id.
     * @param  PublicId  $lineId  The id of the line it adjusts.
     * @param  string  $currency  The invoice's currency.
     */
    public static function of(InvoiceAdjustment $adjustment, PublicId $invoiceId, PublicId $lineId, string $currency): self
    {
        return new self($adjustment->publicId(), $invoiceId, $lineId, $adjustment->type, new Money($adjustment->amount, $currency), $adjustment->reason, $adjustment->created_at);
    }
}
