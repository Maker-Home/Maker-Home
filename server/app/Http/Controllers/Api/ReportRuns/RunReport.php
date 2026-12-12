<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ReportRuns;

use App\Contracts\Reports\ReportDefinition;
use App\Http\Requests\ReportRuns\RunReportRequest;
use App\Http\Resources\Reports\ReportRun;
use App\Services\Reports\ReportRunResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Run a report (docs/design.md REP-2, REP-6, REP-8, REP-9) for a day or a period, any day up to today,
 * with the period before beside it where the report compares periods. Always answered 202: a light
 * report's run is done when it is answered and carries its result, as the caller may see it; a heavy
 * one's is worked in the background, read later by its id, and its person is told when it is ready.
 *
 * A report that holds personal data is run by a key only where the key also holds the permission to
 * export personal data (REP-7). The run is the caller's own and is kept a short time.
 */
final readonly class RunReport
{
    /**
     * @param  ReportRunResources  $resources  Begins the run and writes its answer.
     */
    public function __construct(private ReportRunResources $resources) {}

    /**
     * Run it.
     *
     * @param  RunReportRequest  $request  What it is run for.
     * @param  ReportDefinition  $reportKey  The report the path names.
     * @return ReportRun|Refusal `permissionMissing` naming the report's own permission,
     *                           `exportPermissionNeeded` for a key without the permission to export a
     *                           report that holds personal data, or `invalidArgument` for a day, a group or a
     *                           parameter the report does not take.
     */
    public function __invoke(RunReportRequest $request, ReportDefinition $reportKey): ReportRun|Refusal
    {
        $read = $this->resources->start(Caller::of($request), $reportKey, $request->runInput());

        return $read instanceof Refusal ? $read : ReportRun::ofRead($read);
    }
}
