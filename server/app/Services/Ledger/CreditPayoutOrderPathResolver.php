<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\PathRecordResolver;
use App\Models\Ledger\CreditPayoutOrder;

/**
 * Resolves `creditPayoutOrderId` in a path (docs/design.md SEC-10): an order to pay credit out, by its
 * public id. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class CreditPayoutOrderPathResolver implements PathRecordResolver
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     */
    public function __construct(private LedgerReader $reader) {}

    /**
     * The order an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?CreditPayoutOrder
    {
        return $this->reader->payoutOrder($value);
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
