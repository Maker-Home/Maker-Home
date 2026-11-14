<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Memberships\GraceExtensions;
use App\Models\Memberships\Membership;

/**
 * Grace until the membership changes part binds its own (docs/design.md PAY-26): no membership's grace
 * was moved, so each ends when its plan says.
 */
final readonly class NoGraceExtensions implements GraceExtensions
{
    /**
     * None was moved.
     *
     * @param  Membership  $membership  The membership.
     */
    #[\Override]
    public function graceEndsOn(Membership $membership): null
    {
        return null;
    }
}
