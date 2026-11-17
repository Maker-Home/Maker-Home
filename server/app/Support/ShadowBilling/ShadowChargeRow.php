<?php

declare(strict_types=1);

namespace App\Support\ShadowBilling;

use App\Support\Memberships\Money;

/**
 * One shadow charge as it is stored (docs/design.md MIG-15): what this system would have charged for one
 * term of a membership the import source bills, priced on the day that term fell due. Its row keys never
 * leave the server.
 */
final readonly class ShadowChargeRow
{
    /**
     * @param  int  $key  The row's key.
     * @param  string  $publicId  Its own id.
     * @param  string  $onDay  The day the term fell due, its first day, `Y-m-d`.
     * @param  int  $membershipKey  The membership's row key.
     * @param  string  $membershipId  The membership's public id.
     * @param  int  $payerKey  The row key of who would have paid it.
     * @param  Money  $beforeTax  The price before tax.
     * @param  Money  $tax  The tax on it.
     * @param  Money  $total  The price with its tax.
     */
    public function __construct(
        public int $key,
        public string $publicId,
        public string $onDay,
        public int $membershipKey,
        public string $membershipId,
        public int $payerKey,
        public Money $beforeTax,
        public Money $tax,
        public Money $total,
    ) {}
}
