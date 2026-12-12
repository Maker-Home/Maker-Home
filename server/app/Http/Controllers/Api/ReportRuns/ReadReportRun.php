<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ReportRuns;

use App\Http\Resources\Reports\ReportRun;
use App\Services\Reports\ReportRunResources;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use Illuminate\Http\Request;

/**
 * Read a run of a report (docs/design.md REP-8): how far it has come and, once done, its result as the
 * caller may see it now, worked out again through the permission function. A run is the caller's own:
 * another caller's is refused exactly as an id of no run is refused the caller (SEC-10): not found to a
 * holder of the permission, since no permission gives another caller's run. A key's reading of a done run is recorded as running it is (REP-7).
 */
final readonly class ReadReportRun
{
    /**
     * @param  ReportRunResources  $resources  Writes the run's answer.
     */
    public function __construct(private ReportRunResources $resources) {}

    /**
     * The run.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  KeptReportRun  $reportRunId  The run the path names.
     * @return ReportRun|Refusal What an id of no run is answered the caller, for another caller's run;
     *                           `notFound` for a run whose report the catalogue no longer holds; as running the report, for a caller
     *                           who may no longer run it.
     */
    public function __invoke(Request $request, KeptReportRun $reportRunId): ReportRun|Refusal
    {
        $read = $this->resources->read($request, $reportRunId);

        return $read instanceof Refusal ? $read : ReportRun::ofRead($read);
    }
}
