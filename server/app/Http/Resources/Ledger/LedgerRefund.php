<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\Refund;
use App\Support\PublicId;

/**
 * A refund of a payment, as the API gives it (docs/design.md PAY-10): what it gave back, why and when.
 */
final readonly class LedgerRefund
{
    /**
     * @param  PublicId  $id  The refund's id.
     * @param  Money  $amount  What it gave back, tax included.
     * @param  string  $reason  Why.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     */
    public function __construct(
        public PublicId $id,
        public Money $amount,
        public string $reason,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for a refund.
     *
     * @param  Refund  $refund  The refund.
     * @param  int  $amount  What it gave back, in minor units.
     * @param  string  $currency  The payment's currency.
     */
    public static function of(Refund $refund, int $amount, string $currency): self
    {
        return new self($refund->publicId(), new Money($amount, $currency), $refund->reason, $refund->created_at);
    }
}
