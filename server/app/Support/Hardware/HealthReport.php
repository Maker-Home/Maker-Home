<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * The last report a piece of hardware made of its health (docs/design.md HW-15, R520): every fault it had
 * then, none where it was well, and when it came.
 */
final readonly class HealthReport
{
    /**
     * @param  list<ReportedFault>  $faults  Each fault, in the order the piece sent them.
     * @param  \DateTimeInterface  $reportedAt  When the report came.
     */
    public function __construct(
        public array $faults,
        public \DateTimeInterface $reportedAt,
    ) {}
}
