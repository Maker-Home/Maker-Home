<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Enums\Reports\ExportPath;
use App\Services\Reports\ReportRunAnswers;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use Illuminate\Http\Request;

/**
 * Export a done run of a report that holds no personal data as a CSV file (docs/design.md REP-3, REP-7,
 * ADM-1): its rows as the caller may see them, with the totals last. The export is recorded, who, what,
 * how many rows and to where, and its file is kept a short time with it. A report that holds personal
 * data is refused here and exported by `exportPersonalReportRun`.
 */
final readonly class ExportReportRun
{
    /**
     * @param  ReportRunAnswers  $answers  Exports the run.
     */
    public function __construct(private ReportRunAnswers $answers) {}

    /**
     * The file.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  KeptReportRun  $reportRunId  The run the path names.
     * @return StoredFileDownload|Refusal `exportPermissionNeeded` for a report that holds personal data,
     *                                    `notFound` for another caller's run, `unavailable` for a run not
     *                                    done or where no file can be kept now.
     */
    public function __invoke(Request $request, KeptReportRun $reportRunId): StoredFileDownload|Refusal
    {
        return $this->answers->export(Caller::of($request), $reportRunId, ExportPath::Download, AddressFacts::of($request)->callerAddress());
    }
}
