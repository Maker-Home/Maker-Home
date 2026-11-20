<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Certifications\CertificationHolding;

/**
 * One holding of a certification with the last day it counts (docs/design.md CERT-6, PRM-8): the day it
 * stops counting is the day after, and a holding of a certification that never expires counts with no
 * end. The holding is the record a caller is asked of before the certification is named to them.
 */
final readonly class CountingHolding
{
    /**
     * @param  CertificationHolding  $holding  The holding, with its certification read.
     * @param  ?string  $countsUntil  The last day it counts, `Y-m-d`, the last day it is due for renewal; null where it never expires.
     */
    public function __construct(
        public CertificationHolding $holding,
        public ?string $countsUntil,
    ) {}
}
