<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\PathRecordResolver;
use App\Models\LegacySubscriptions\HeldPayment;

/**
 * Resolves `heldPaymentId` in a path (docs/design.md SEC-10): a held payment, by its public id. It is no
 * person's record, so whether the caller may reach it is the permission for every record.
 */
final readonly class HeldPaymentPathResolver implements PathRecordResolver
{
    /**
     * @param  HeldPayments  $held  Finds the held payment.
     */
    public function __construct(private HeldPayments $held) {}

    /**
     * The held payment an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?HeldPayment
    {
        return $this->held->find($value);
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
