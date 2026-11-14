<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

/**
 * A parameter of a report beyond its day or period (docs/design.md REP-3).
 */
final readonly class ReportParameterDefinition
{
    /**
     * @param  string  $name  Its name, as a run's `parameters` key.
     * @param  string  $description  What it narrows.
     * @param  list<string>  $choices  The values it takes; empty for any text.
     * @param  bool  $required  Whether a run must give it.
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $choices,
        public bool $required,
    ) {}
}
