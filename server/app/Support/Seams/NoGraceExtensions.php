<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Seams\SeamDefault;
use App\Models\Memberships\Membership;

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
    public function graceEndsOn(array $memberships, \DateTimeImmutable $at): array
    {
        return [];
    }
}
