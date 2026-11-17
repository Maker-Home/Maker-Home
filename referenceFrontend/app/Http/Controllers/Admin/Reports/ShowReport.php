<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\ReportRun;
use App\ApiClient\ReportRunState;
use App\ApiClient\SavedView;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A report's page (docs/design.md REP-1, REP-2, REP-3, REP-8, REP-9, ADM-1): `GET /admin/reports/{reportKey}`,
 * and the same page for one of the caller's saved views of it (`/savedViews/{savedViewId}`), for a run of
 * it (`/runs/{reportRunId}`), and for a run asked from a view. It reads the report (`readReport`), with
 * its definitions, its parameters and its columns; the caller's saved views of it, for a person who keeps
 * views (`listSavedViews`); and the run the address names (`readReportRun`). The form is filled from that
 * run, or from the view, or left empty. A run still being worked is read again by the page, as a pending
 * charge is; a run cut short cannot be exported. A run of another report is shown at its own report's
 * address.
 */
final readonly class ShowReport
{
    /** How long a run still being worked is waited for before the page reads it again, in seconds. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /**
     * @param  ApiClient  $api  The API.
     * @param  ReportViews  $views  The caller's saved views.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $answers  The refused page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private ReportViews $views,
        private CurrentPerson $access,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private Factory $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose route may name a saved view (`savedViewId`) and a run
     *                            (`reportRunId`).
     * @param  string  $reportKey  The report's key, from the path.
     */
    public function __invoke(Request $request, string $reportKey): Response|RedirectResponse
    {
        $savedViewId = self::pathPart($request, 'savedViewId');
        $reportRunId = self::pathPart($request, 'reportRunId');
        $report = $this->api->readReport($reportKey);
        if ($report instanceof Refusal) {
            return $this->answers->refusedPage($report, 'readReport', 'Report');
        }
        $keepsViews = $this->access->holds(PermissionKey::ReportsSavedViewOwn);
        $views = $keepsViews ? $this->views->of($reportKey) : [];
        if ($views instanceof Refusal) {
            return $this->answers->refusedPage($views, 'listSavedViews', $report->name);
        }
        $view = $savedViewId === null ? null : ReportViews::find($views, $savedViewId);
        if ($savedViewId !== null && $view === null) {
            return $this->answers->shownRefusedPage(new ShownRefusal('notFound', 'This saved view was not found. It may have been deleted.'), $report->name);
        }
        $run = $reportRunId === null ? null : $this->api->readReportRun($reportRunId);
        if ($run instanceof Refusal) {
            return $this->answers->refusedPage($run, 'readReportRun', $report->name);
        }
        if ($run instanceof ReportRun && $run->reportKey !== $reportKey) {
            return new RedirectResponse($this->urls->route('admin.reports.run', ['reportKey' => $run->reportKey, 'reportRunId' => $run->id]), 303);
        }
        $forADay = ReportWords::forADay($report);
        $choices = match (true) {
            $run instanceof ReportRun => ReportChoices::ofRun($run, $forADay),
            $view instanceof SavedView => ReportChoices::ofView($view),
            default => new ReportChoices,
        };
        $done = $run instanceof ReportRun && $run->state === ReportRunState::Done && $run->result !== null;
        $exportsPersonalData = $report->holdsPersonalData;

        return new Response($this->pages->make('admin.reports.show', [
            'report' => $report,
            'forADay' => $forADay,
            'keepsViews' => $keepsViews,
            'views' => $views,
            'view' => $view,
            'run' => $run,
            'done' => $done,
            'choices' => $choices,
            'mayExport' => ! $exportsPersonalData || $this->access->holds(PermissionKey::ReportsPersonalDataExport),
            'checkAgainSeconds' => self::CHECK_AGAIN_SECONDS,
            'here' => $this->here($reportKey, $view, $run),
            'viewQuery' => $choices->query(),
        ])->render());
    }

    /**
     * A part of the path the route names, where it does.
     *
     * @param  Request  $request  The request.
     * @param  string  $name  The part's name.
     * @return ?string Null where the route names no such part.
     */
    private static function pathPart(Request $request, string $name): ?string
    {
        $value = $request->route($name);

        return is_string($value) ? $value : null;
    }

    /**
     * The page's own address.
     *
     * @param  string  $reportKey  The report's key.
     * @param  ?SavedView  $view  The view it opens.
     * @param  ?ReportRun  $run  The run it shows.
     */
    private function here(string $reportKey, ?SavedView $view, ?ReportRun $run): string
    {
        return match (true) {
            $view !== null && $run !== null => $this->urls->route('admin.reports.viewRun', ['reportKey' => $reportKey, 'savedViewId' => $view->id, 'reportRunId' => $run->id]),
            $run !== null => $this->urls->route('admin.reports.run', ['reportKey' => $reportKey, 'reportRunId' => $run->id]),
            $view !== null => $this->urls->route('admin.reports.view', ['reportKey' => $reportKey, 'savedViewId' => $view->id]),
            default => $this->urls->route('admin.reports.show', ['reportKey' => $reportKey]),
        };
    }
}
