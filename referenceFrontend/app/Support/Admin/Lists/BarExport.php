<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * Export in a list's bar (docs/design.md ADM-1, REP-7): the list's report, its filters as the report takes
 * them, its order, the list's own path, which a refusal leads back to, and whether the person may run the
 * report, as the API's catalogue of the reports they may run says it ({@see RunnableReports}).
 */
final readonly class BarExport
{
    /**
     * @param  string  $report  The report's key.
     * @param  array<string, string>  $parameters  The list's filters as the report's parameters, by name.
     * @param  ?string  $sort  The list's order; null for its own.
     * @param  string  $list  The list's path alone.
     * @param  bool  $mayRun  Whether Export is drawn to be pressed: false where the person does not hold the
     *                        permission that runs reports, or the catalogue leaves the report out.
     */
    public function __construct(
        public string $report,
        public array $parameters,
        public ?string $sort,
        public string $list,
        public bool $mayRun = true,
    ) {}
}
