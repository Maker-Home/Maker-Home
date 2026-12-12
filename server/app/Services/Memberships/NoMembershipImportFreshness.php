<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Models\Memberships\Membership;

/**
 * When the import source last brought a membership, until the imports part binds its own: never, since
 * nothing has been imported.
 */
final readonly class NoMembershipImportFreshness implements MembershipImportFreshness
{
    /**
     * Never.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, ?\DateTimeImmutable>
     */
    #[\Override]
    public function getLastImportedAt(array $memberships): array
    {
        return array_fill_keys(array_map(static fn (Membership $membership): int => $membership->id, $memberships), null);
    }

    /**
     * Never.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, ?\DateTimeImmutable>
     */
    #[\Override]
    public function getLastImportedAtByBiller(array $memberships): array
    {
        return $this->getLastImportedAt($memberships);
    }
}
