<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Http\Resources\Reports\Report;
use App\Http\Resources\Reports\ReportList;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * List the reports the caller may run (docs/design.md REP-1, REP-4, REP-6): each with the written
 * definition of what it counts, its parameters and columns. A report whose own permission the caller
 * does not hold, or that holds personal data where a key lacks the permission to export it, is not
 * listed.
 */
final readonly class ListReports
{
    /**
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportEngine  $engine  Whether the caller may run each.
     */
    public function __construct(
        private ReportDefinitions $definitions,
        private ReportEngine $engine,
    ) {}

    /**
     * The reports.
     *
     * @param  Request  $request  The request, which names the caller.
     */
    public function __invoke(Request $request): ReportList
    {
        $caller = Caller::of($request);
        $items = [];
        foreach ($this->definitions->all() as $definition) {
            if ($this->engine->mayRun($caller, $definition) === true) {
                $items[] = Report::of($definition);
            }
        }

        return new ReportList($items);
    }
}
