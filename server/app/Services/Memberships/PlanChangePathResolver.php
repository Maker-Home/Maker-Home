<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\PathRecordResolver;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;

/**
 * Resolves `planChangeId` in a path (docs/design.md SEC-10): a change of plan, by its public id, of the
 * membership the path named before it; a change of another membership names nothing. Whether the caller may
 * reach it, through the person its membership belongs to (PRM-15), is the permission function's, asked next.
 */
final readonly class PlanChangePathResolver implements PathRecordResolver
{
    /**
     * The change an id names, of the membership before it.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: `membershipId`, the membership.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?MembershipPlanChange
    {
        $membership = $resolvedBefore['membershipId'] ?? null;

        return $membership instanceof Membership ? MembershipPlanChange::query()->where('membership_id', $membership->id)->where('public_id', $value)->first() : null;
    }

    /**
     * The record it is a part of: it narrows to the `membershipId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'membershipId';
    }
}
