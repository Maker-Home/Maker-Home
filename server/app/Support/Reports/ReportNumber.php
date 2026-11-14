<?php

declare(strict_types=1);

namespace App\Support\Reports;

/**
 * The written definition of one thing a report counts or shows (docs/design.md REP-1): "on file",
 * "standing", "joined". It is shown beside the report, and the report computes it as it says.
 */
final readonly class ReportNumber
{
    /**
     * @param  string  $name  The word, as the report's columns use it.
     * @param  string  $definition  What it means, in plain sentences.
     */
    public function __construct(
        public string $name,
        public string $definition,
    ) {}
}
