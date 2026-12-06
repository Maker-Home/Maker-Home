<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * The last report a piece of hardware made of its health (docs/design.md HW-15, R520): every fault it had
 * then, none where it was well, when it came, and what it said it showed (HW-14).
 */
final readonly class HealthReport
{
    /**
     * @param  list<ReportedFault>  $faults  Each fault, in the order the piece sent them.
     * @param  \DateTimeInterface  $reportedAt  When the report came.
     * @param  ?Showing  $showing  What it said it showed, and since when; null where it said nothing.
     */
    public function __construct(
        public array $faults,
        public \DateTimeInterface $reportedAt,
        public ?Showing $showing = null,
    ) {}
}
