<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ReportRunState;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/reports/{reportKey}/export`: Export on an admin list (docs/design.md ADM-1, REP-3, REP-7).
 * It runs the list's report for today with the list's filters, sent as the report's parameters, and its
 * order where the list sends one (`runReport`), and sends the same form on to the run's export ({@see ExportReportRun}), which gives the
 * file, a report that holds personal data after the dialog that confirms it is you. The form is sent on
 * as it is, by a redirect that keeps it (307), so the dialog's answer exports that run and runs nothing again.
 * A run not done straight away, or cut short, goes to the run's page, which says so. A refusal goes back to
 * the list in the API's words.
 */
final readonly class ExportListReport
{
    /** The form's name on the list. */
    public const string FORM = 'listExport';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  FormOutcome  $outcome  Where the browser goes on a refusal.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the report's parameters and the list's address.
     * @param  string  $reportKey  The report's key, from the path.
     */
    public function __invoke(Request $request, string $reportKey): RedirectResponse
    {
        $back = ListViews::listOf($request) ?? $this->urls->route('admin.reports.show', ['reportKey' => $reportKey]);
        $run = $this->api->runReport($reportKey, ReportChoices::ofViewForm($request)->toRun());
        if ($run instanceof Refusal) {
            return $this->outcome->refused($request, $run, 'runReport', self::FORM, $back);
        }
        $done = $run->state === ReportRunState::Done && $run->result !== null && ! $run->result->truncated;
        if (! $done) {
            return new RedirectResponse($this->urls->route('admin.reports.run', ['reportKey' => $reportKey, 'reportRunId' => $run->id]), 303);
        }

        return new RedirectResponse($this->urls->route('admin.reports.runs.export', ['reportKey' => $reportKey, 'reportRunId' => $run->id]), 307);
    }
}
