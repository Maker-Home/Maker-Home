<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\Membership;

/**
 * Where an admin moved the day grace ends for one membership (docs/design.md PAY-26): standing asks it,
 * and nothing else moves that day. It reads and writes nothing.
 *
 * Until the membership changes part binds its own, the default answers that no grace was moved.
 */
interface GraceExtensions
{
    /**
     * The day grace ends for the membership, where it was moved.
     *
     * @param  Membership  $membership  The membership.
     * @return ?string The last day of grace, `Y-m-d`; null where grace ends when its plan says.
     */
    public function graceEndsOn(Membership $membership): ?string;
}
