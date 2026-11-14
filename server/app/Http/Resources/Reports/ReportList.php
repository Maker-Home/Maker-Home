<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

/**
 * The reports of the catalogue the caller may run (docs/design.md REP-4), by key. The catalogue is
 * short and fixed by the code, so it is one page.
 */
final readonly class ReportList
{
    /**
     * @param  list<Report>  $items  The reports.
     */
    public function __construct(public array $items) {}
}
