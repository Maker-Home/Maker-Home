<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Reports\Report;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the reports the caller may run (REP-1, REP-4, REP-6), by key: each with the written definition of
 * what it counts, its parameters and columns.
 *
 * A report whose own permission the caller does not hold, or that holds personal data where a key lacks the
 * permission to export it, is not listed. The catalogue is cut to the caller first, then paged by the shared
 * pager.
 */
final readonly class ListReports
{
    /**
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportEngine  $engine  Whether the caller may run each.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private ReportDefinitions $definitions,
        private ReportEngine $engine,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the reports.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<Report>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $runnable = [];
        foreach ($this->definitions->all() as $definition) {
            if ($this->engine->mayRun($caller, $definition) === true) {
                $runnable[] = $definition;
            }
        }
        $sliced = $this->pager->slice($runnable, $request->page(), static fn (ReportDefinition $definition): string => $definition->key(), boundTo: 'reports');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(Report::of(...), $sliced->items));
    }
}
