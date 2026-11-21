<?php

declare(strict_types=1);

namespace App\Support\Permissions;

/**
 * Where a person's holding of a certification a role needs stands today, as a role's holding reads it
 * (docs/design.md PRM-7, PRM-8, CERT-6, CERT-8): whether it counts, the day it stopped counting where it
 * does not, and the day it stops counting where it is due for renewal now, inside the window the warning
 * of CERT-8 is sent in. Worked out when asked, never stored.
 */
final readonly class NeededStanding
{
    /**
     * @param  bool  $counts  Whether it counts today: current or due for renewal, of a certification not deleted.
     * @param  ?string  $stoppedOn  The day it stopped counting, `Y-m-d`: the day after its last valid day, or the day it was revoked; null while it counts, and for a holding of a deleted certification.
     * @param  ?string  $stopsOn  The first day it no longer counts, `Y-m-d`, where it is due for renewal now; null otherwise.
     * @param  bool  $revoked  Whether it does not count because it was revoked.
     */
    public function __construct(
        public bool $counts,
        public ?string $stoppedOn,
        public ?string $stopsOn,
        public bool $revoked = false,
    ) {}
}
