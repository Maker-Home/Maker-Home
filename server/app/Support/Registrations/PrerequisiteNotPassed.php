<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Certifications\Certification;

/**
 * A later registration whose earlier session's attendance was submitted without its person's completion, so
 * that it needs certifications its person neither holds nor has on its way otherwise (docs/design.md
 * CERT-5): the later seat, the earlier seat whose attendance opened the window to register for another class,
 * what it missed, and when that attendance was submitted. Worked out when asked and never stored (P6).
 */
final readonly class PrerequisiteNotPassed
{
    /**
     * @param  SessionSeat  $later  The later registration, not canceled, whose class has not started.
     * @param  SessionSeat  $earlier  The earlier registration not completed, the one whose attendance was submitted last where several were.
     * @param  non-empty-list<Certification>  $missed  The certifications the later one needs that it missed.
     * @param  \DateTimeImmutable  $submittedAt  When the earlier session's attendance was submitted.
     */
    public function __construct(
        public SessionSeat $later,
        public SessionSeat $earlier,
        public array $missed,
        public \DateTimeImmutable $submittedAt,
    ) {}
}
