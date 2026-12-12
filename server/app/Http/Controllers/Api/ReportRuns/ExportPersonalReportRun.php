<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ReportRuns;

use App\Services\Reports\ReportRunResources;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use Illuminate\Http\Request;

/**
 * Export a done run as a CSV file, of a report given as one: the voting roll or the accounting export
 * (docs/design.md REP-3, REP-7, SEC-59, MEM-17, PAY-15). Each holds the personal data of more than
 * one person, so it asks the permission to export personal data and a reauthentication each time. Its rows
 * are as the caller may see them; the export is recorded with its row count and how many people it
 * held, and its file is kept a short time with it.
 */
final readonly class ExportPersonalReportRun
{
    /**
     * @param  ReportRunResources  $resources  Exports the run.
     */
    public function __construct(private ReportRunResources $resources) {}

    /**
     * The file.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  KeptReportRun  $reportRunId  The run the path names.
     * @return StoredFileDownload|Refusal What an id of no run is answered the caller, for another caller's
     *                                    run; `notFound` for a run of a report gone or not given as a file, `unavailable` for a run not done or where no
     *                                    file can be kept now.
     */
    public function __invoke(Request $request, KeptReportRun $reportRunId): StoredFileDownload|Refusal
    {
        return $this->resources->export($request, $reportRunId);
    }
}
