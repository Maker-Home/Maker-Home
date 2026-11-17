<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Enums\Certifications\CertificationState;
use App\Services\Certifications\CertificationStandings;

/**
 * Where one holding of a certification stands on a day, with the days of its latest period (docs/design.md
 * CERT-6, CERT-7), as {@see CertificationStandings} works it out. Every day is `Y-m-d`, in the
 * organization's time zone, and every range includes both its ends.
 */
final readonly class CertificationStanding
{
    /**
     * @param  CertificationState  $state  Where it stands on the day.
     * @param  string  $validFrom  The first day of its latest period: the later of the period's start and
     *                             the day a change of the validity period took effect. It is ahead of the
     *                             day after a renewal made early.
     * @param  ?string  $validUntil  The last day it counts; null where it never expires.
     * @param  ?string  $renewableFrom  The first day it may be renewed: renewal opens; null where it never expires.
     * @param  ?string  $renewableUntil  The last day it may be renewed before it lapses; null where it never expires.
     */
    public function __construct(
        public CertificationState $state,
        public string $validFrom,
        public ?string $validUntil,
        public ?string $renewableFrom,
        public ?string $renewableUntil,
    ) {}
}
