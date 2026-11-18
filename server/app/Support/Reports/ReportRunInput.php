<?php

declare(strict_types=1);

namespace App\Support\Reports;

/**
 * What a run of a report was asked for, as its form request read it (docs/design.md REP-2, REP-3,
 * REP-9): the day or the period, whether to set the period before beside it, a column to group by, and
 * the report's own parameters. What is left out takes its default when the run is begun.
 */
final readonly class ReportRunInput
{
    /**
     * @param  ?string  $on  The day of a report of one day, `Y-m-d`; null for today.
     * @param  ?string  $from  The first day of a report of a period, `Y-m-d`.
     * @param  ?string  $to  The last day of a report of a period, `Y-m-d`.
     * @param  bool  $comparePrevious  Whether the totals of the period just before are set beside.
     * @param  ?string  $groupBy  The key of a column to group the rows by; null for none.
     * @param  array<string, string>  $parameters  The report's own parameters, by name.
     * @param  ?string  $sort  The order of a list's report; null for the list's own.
     */
    public function __construct(
        public ?string $on = null,
        public ?string $from = null,
        public ?string $to = null,
        public bool $comparePrevious = false,
        public ?string $groupBy = null,
        public array $parameters = [],
        public ?string $sort = null,
    ) {}
}
