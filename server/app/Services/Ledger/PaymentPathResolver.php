<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\PathRecordResolver;
use App\Models\Ledger\Payment;

/**
 * Resolves `paymentId` in a path (docs/design.md SEC-10): a payment, by its public id. Whether the caller
 * may reach it, as its payer or by a relationship to the payer (PRM-15), is the permission function's,
 * asked next.
 */
final readonly class PaymentPathResolver implements PathRecordResolver
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     */
    public function __construct(private LedgerReader $reader) {}

    /**
     * The payment an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Payment
    {
        return $this->reader->payment($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
