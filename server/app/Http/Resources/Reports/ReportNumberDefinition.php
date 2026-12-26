<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Support\Contract\Example;

/**
 * The written definition of one thing a report counts or shows (REP-1).
 */
#[Example(['name' => 'Members', 'definition' => 'People whose membership is in good standing or in grace on the day.'])]
final readonly class ReportNumberDefinition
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
