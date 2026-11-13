<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditReadAllowance;

/**
 * An allowance that is the same for every record: a caller who may see every kept-apart value, or none.
 */
final readonly class FixedAuditReadAllowance implements AuditReadAllowance
{
    /**
     * @param  bool  $sensitiveValues  Whether the caller may see kept-apart values.
     */
    public function __construct(private bool $sensitiveValues) {}

    /**
     * The same answer for every record.
     *
     * @param  string  $recordKind  The kind of record.
     * @param  string  $recordPublicId  The record's public id.
     */
    #[\Override]
    public function maySeeSensitiveValues(string $recordKind, string $recordPublicId): bool
    {
        return $this->sensitiveValues;
    }
}
