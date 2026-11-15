<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Catalogue\VisibilityClass;

/**
 * A parameter of a report beyond its day or period (docs/design.md REP-3): what a run may narrow it to,
 * such as one standing. A value is text; where the report lists its choices, a value is one of them.
 *
 * A parameter that keeps the rows to those whose field has a value tells that field of every row it
 * keeps, so it says the visibility class of that field, and a run given it is refused to a caller who
 * does not see that class for everyone (SEC-10, API-5, REP-7), as a list refuses such a filter.
 */
final readonly class ReportParameter
{
    /**
     * @param  string  $name  lowerCamelCase, unique within the report.
     * @param  string  $description  What it narrows, for a person.
     * @param  list<string>  $choices  The values it takes; empty for any text of up to 200 characters.
     * @param  bool  $required  Whether a run must give it.
     * @param  ?VisibilityClass  $filters  The class of the person's field it keeps the rows to; null for a
     *                                     parameter that filters on nothing of a person.
     *
     * @throws \InvalidArgumentException For a name that is not lowerCamelCase.
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $choices = [],
        public bool $required = false,
        public ?VisibilityClass $filters = null,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $name) !== 1) {
            throw new \InvalidArgumentException("A report parameter's name is lowerCamelCase: {$name}.");
        }
    }
}
