<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Http\Requests\Reports\RunReportRequest;
use App\Http\Resources\Reports\ReportRun;
use App\Services\Reports\ReportRunAnswers;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Run a report (docs/design.md REP-2, REP-6, REP-8, REP-9) for a day or a period, any day up to today,
 * with the period before beside it where the report compares periods. Always answered 202: a light
 * report's run is done when it is answered and carries its result, as the caller may see it; a heavy
 * one's is worked in the background, read later by its id, and its person is told when it is ready.
 *
 * A report that holds personal data is run by a key only where the key also holds the permission to
 * export personal data, and its result answered to a key is recorded as an export, with its row count
 * (REP-7, PRM-12). Answered to a person, it is recorded once as their run shown to them, with its row
 * count, as a sensitive read (AUD-2). The run is the caller's own and is kept a short time.
 */
final readonly class RunReport
{
    /**
     * @param  ReportRunAnswers  $answers  Begins the run and writes its answer.
     */
    public function __construct(private ReportRunAnswers $answers) {}

    /**
     * Run it.
     *
     * @param  RunReportRequest  $request  What it is run for.
     * @param  ReportDefinition  $reportKey  The report the path names.
     * @return ReportRun|Refusal `permissionMissing` naming the report's own permission,
     *                           `exportPermissionNeeded` for a key without the permission to export a
     *                           report that holds personal data, or `malformed` for a day, a group or a
     *                           parameter the report does not take.
     */
    public function __invoke(RunReportRequest $request, ReportDefinition $reportKey): ReportRun|Refusal
    {
        $read = $this->answers->start(Caller::of($request), $reportKey, $request->runInput(), AddressFacts::of($request)->callerAddress());

        return $read instanceof Refusal ? $read : ReportRun::ofRead($read);
    }
}
