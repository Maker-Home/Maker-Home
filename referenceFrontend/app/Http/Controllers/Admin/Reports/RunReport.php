<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/reports/{reportKey}/runs`: runs a report for a day or a period (docs/design.md REP-2,
 * REP-8, REP-9), by `runReport`, with what its form sent ({@see ReportChoices}). The browser goes to the
 * run's page, which reads it: done there for a light report, or still being worked for a heavy one. A run
 * asked from a saved view goes to the run's page under that view, so the view can be updated from it. A
 * refusal goes back to the form, with what was typed and the API's words on the field at fault.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RunReport
{
    /** The shape of an id the API gives. */
    private const string ID = Ids::REGEX;

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $reportKey  The report's key, from the path.
     */
    public function __invoke(Request $request, string $reportKey): RedirectResponse
    {
        $viewId = FormInput::text($request, ReportChoices::VIEW);
        $viewId = preg_match(self::ID, $viewId) === 1 ? $viewId : null;
        $run = $this->api->runReport($reportKey, ReportChoices::ofForm($request)->toRun());
        if ($run instanceof Refusal) {
            $back = $viewId === null
                ? $this->urls->route('admin.reports.show', ['reportKey' => $reportKey])
                : $this->urls->route('admin.reports.view', ['reportKey' => $reportKey, 'savedViewId' => $viewId]);

            return $this->outcome->refused($request, $run, 'runReport', ReportChoices::FORM, $back);
        }
        $page = $viewId === null
            ? $this->urls->route('admin.reports.run', ['reportKey' => $reportKey, 'reportRunId' => $run->id])
            : $this->urls->route('admin.reports.viewRun', ['reportKey' => $reportKey, 'savedViewId' => $viewId, 'reportRunId' => $run->id]);

        return new RedirectResponse($page, 303);
    }
}
