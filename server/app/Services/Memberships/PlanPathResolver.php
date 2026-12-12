<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\PathRecordResolver;
use App\Models\Memberships\Plan;

/**
 * Resolves `planId` in a path (docs/design.md SEC-10): a plan, by its public id. Whether the caller may
 * reach it is the permission function's, asked next.
 */
final readonly class PlanPathResolver implements PathRecordResolver
{
    /**
     * @param  PlanService  $plans  The plans.
     */
    public function __construct(private PlanService $plans) {}

    /**
     * The plan an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow a plan.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Plan
    {
        return $this->plans->find($value);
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
