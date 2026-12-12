<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\PathRecordResolver;
use App\Models\PaymentReports\Dispute;

/**
 * Resolves `disputeId` in a path (docs/design.md SEC-10): a dispute, by its public id. Whether the caller
 * may reach it is the permission function's, asked next.
 */
final readonly class DisputePathResolver implements PathRecordResolver
{
    /**
     * @param  Disputes  $disputes  The disputes.
     */
    public function __construct(private Disputes $disputes) {}

    /**
     * The dispute an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Dispute
    {
        return $this->disputes->find($value);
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
