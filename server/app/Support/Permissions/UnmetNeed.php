<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Certifications\Certification;

/**
 * A certification a role needs that does not count for one holder of the role now (docs/design.md PRM-7,
 * PRM-8), with the day it stopped counting. Worked out when asked, never stored.
 */
final readonly class UnmetNeed
{
    /**
     * @param  Certification  $certification  The certification the role needs.
     * @param  ?string  $since  The day it stopped counting for the holder, `Y-m-d`; null where they never held it, or it is deleted.
     * @param  bool  $revoked  Whether it stopped because the holder's holding was revoked; false where it ran out, or they never held it.
     */
    public function __construct(
        public Certification $certification,
        public ?string $since,
        public bool $revoked,
    ) {}
}
