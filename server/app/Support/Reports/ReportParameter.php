<?php

declare(strict_types=1);

namespace App\Support\Reports;

/**
 * A parameter of a report beyond its day or period (docs/design.md REP-3): what a run may narrow it to,
 * such as one standing. A value is text; where the report lists its choices, a value is one of them.
 */
final readonly class ReportParameter
{
    /**
     * @param  string  $name  lowerCamelCase, unique within the report.
     * @param  string  $description  What it narrows, for a person.
     * @param  list<string>  $choices  The values it takes; empty for any text of up to 200 characters.
     * @param  bool  $required  Whether a run must give it.
     *
     * @throws \InvalidArgumentException For a name that is not lowerCamelCase.
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $choices = [],
        public bool $required = false,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $name) !== 1) {
            throw new \InvalidArgumentException("A report parameter's name is lowerCamelCase: {$name}.");
        }
    }
}
