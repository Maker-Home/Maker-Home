<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Services\Reports\ReportRunAnswers;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use Illuminate\Http\Request;

/**
 * Export a done run as a CSV file, of a report given as one: the voting roll or the accounting export
 * (docs/design.md REP-3, REP-7, AUD-2, SEC-59, MEM-17, PAY-15). Each holds the personal data of more than
 * one person, so it asks the permission to export personal data and a reauthentication each time. Its rows
 * are as the caller may see them; the export is recorded with its row count and how many people it
 * held, and its file is kept a short time with it.
 */
final readonly class ExportPersonalReportRun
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
     * @return StoredFileDownload|Refusal `notFound` for another caller's run or a run of a report not
     *                                    given as a file, `unavailable` for a run not done or where no
     *                                    file can be kept now.
     */
    public function __invoke(Request $request, KeptReportRun $reportRunId): StoredFileDownload|Refusal
    {
        return $this->answers->export(Caller::of($request), $reportRunId, AddressFacts::of($request)->callerAddress());
    }
}
