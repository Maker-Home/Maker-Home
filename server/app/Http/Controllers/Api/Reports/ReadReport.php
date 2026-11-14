<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Http\Resources\Reports\Report;
use App\Services\Reports\ReportEngine;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one report of the catalogue (docs/design.md REP-1, REP-4): the written definition of every thing
 * it counts, its parameters, its columns and what running it needs.
 */
final readonly class ReadReport
{
    /**
     * @param  ReportEngine  $engine  Whether the caller may run it.
     */
    public function __construct(private ReportEngine $engine) {}

    /**
     * The report.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ReportDefinition  $reportKey  The report the path names.
     * @return Report|Refusal `permissionMissing` naming the report's own permission where the caller may
     *                        not run it, or `exportPermissionNeeded` for a key asking a personal report
     *                        without the permission to export personal data.
     */
    public function __invoke(Request $request, ReportDefinition $reportKey): Report|Refusal
    {
        $allowed = $this->engine->mayRun(Caller::of($request), $reportKey);

        return $allowed === true ? Report::of($reportKey) : $allowed;
    }
}
