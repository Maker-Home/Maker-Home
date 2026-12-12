<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Contracts\PathRecordResolver;
use App\Models\Reimbursements\ReimbursementRequest;

/**
 * Resolves `reimbursementRequestId` in a path to its reimbursement request (docs/design.md SEC-10): whether the
 * caller may reach it, as the person who asked or by a role, is the permission function's, asked next, and
 * one the caller may not reach is answered as one that names nothing.
 */
final readonly class ReimbursementRequestPathResolver implements PathRecordResolver
{
    /**
     * @param  ReimbursementRequestReader  $reader  The requests.
     */
    public function __construct(private ReimbursementRequestReader $reader) {}

    /**
     * The request an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ReimbursementRequest
    {
        return $this->reader->find($value);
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
