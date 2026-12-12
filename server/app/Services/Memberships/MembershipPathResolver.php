<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\PathRecordResolver;
use App\Models\Memberships\Membership;

/**
 * Resolves `membershipId` in a path (docs/design.md SEC-10): a membership, by its public id. Whether the
 * caller may reach it, as its holder or by a relationship (PRM-15), is the permission function's, asked
 * next.
 */
final readonly class MembershipPathResolver implements PathRecordResolver
{
    /**
     * @param  MembershipRepository  $memberships  The memberships.
     */
    public function __construct(private MembershipRepository $memberships) {}

    /**
     * The membership an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Membership
    {
        return $this->memberships->find($value);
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
