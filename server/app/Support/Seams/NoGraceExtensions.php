<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Seams\SeamDefault;
use App\Models\Memberships\Membership;
use Illuminate\Database\Query\Builder;

/**
 * Grace until the membership changes part binds its own (docs/design.md PAY-26): no membership's grace
 * was moved, so each ends when its plan says.
 */
final readonly class NoGraceExtensions implements GraceExtensions, SeamDefault
{
    /**
     * None was moved.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, string>
     */
    #[\Override]
    public function getGraceEndDates(array $memberships, \DateTimeImmutable $at): array
    {
        return [];
    }

    /**
     * None was moved, so no membership has a history.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}>>
     */
    #[\Override]
    public function getHistoriesByMembership(array $memberships): array
    {
        return [];
    }

    /**
     * Nothing to read beside the spans.
     *
     * @param  list<int>  $membershipKeys  The memberships' row keys.
     */
    #[\Override]
    public function getHistoryQuery(array $membershipKeys): ?Builder
    {
        return null;
    }

    /**
     * No row is ever read, so none is given.
     *
     * @param  object  $row  A row.
     * @return array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}
     *
     * @throws \LogicException Always: this default reads no rows.
     */
    #[\Override]
    public function readHistoryRow(object $row): array
    {
        throw new \LogicException('No grace was moved, so no row of it is read.');
    }
}
