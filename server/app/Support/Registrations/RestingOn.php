<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Certifications\Certification;

/**
 * A certification a registration needs, not held, that is on its way, with the earlier registration that
 * gives it (docs/design.md CERT-5). Worked out when asked and never stored (P6).
 */
final readonly class RestingOn
{
    /**
     * @param  Certification  $certification  The certification.
     * @param  SessionSeat  $earlier  The earlier registration that gives it.
     */
    public function __construct(
        public Certification $certification,
        public SessionSeat $earlier,
    ) {}
}
