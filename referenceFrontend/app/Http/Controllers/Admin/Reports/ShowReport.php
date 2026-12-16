<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ReportRun;
use App\ApiClient\ReportRunState;
use App\ApiClient\SavedView;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A report's page (docs/design.md REP-1, REP-2, REP-3, REP-8, REP-9, ADM-1): `GET /admin/reports/{reportKey}`,
 * and the same page for one of the caller's saved views of it (`/saved-views/{savedViewId}`), for a run of
 * it (`/runs/{reportRunId}`), and for a run asked from a view. It reads the report (`readReport`), with
 * its definitions, its parameters and its columns; the caller's saved views of it (`listSavedViews`),
 * which every person who may open the report keeps; and the run the address names (`readReportRun`). The form is filled from that
 * run, or from the view, or left empty. A run still being worked is read again by the page, as a pending
 * charge is. Export is drawn only on a report given as a file, the voting roll and the accounting export
 * (REP-3), for a run done and whole, and disabled for a person who may not export personal data. A run of another report is shown at its own report's
 * address.
 *
 * Update view's save acts in place (public/assets/parts.js) on the view's own page: it redraws the head,
 * the line that names the view, and the form with the view's choices ({@see self::VIEW}). Run, Export,
 * Save view and Delete view each go on to another address (a run, a file, the new view, the report), so
 * each is a page of its own, and Saved views only leads to other views.
 */
final readonly class ShowReport
{
    /** The parts a view's update redraws: the head, the line that names the view, and the form with its choices. */
    public const string VIEW = 'reportHead reportViewName reportRunForm';

    /** How long a run still being worked is waited for before the page reads it again, in seconds. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ReportViews  $views  The caller's saved views.
     * @param  AdminResponses  $responses  The refused page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ReportViews $views,
        private AdminResponses $responses,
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
        $this->access->token();
        $savedViewId = self::pathPart($request, 'savedViewId');
        $reportRunId = self::pathPart($request, 'reportRunId');
        $report = $this->pool->readReport($reportKey)->answer();
        if ($report instanceof Refusal) {
            return $this->responses->refusedPage($report, 'readReport', 'Report');
        }
        // Once the report is given: the caller's views of it and the run the address names, together.
        $this->views->ask($reportKey);
        $askedRun = $reportRunId === null ? null : $this->pool->readReportRun($reportRunId);
        $views = $this->views->of($reportKey);
        if ($views instanceof Refusal) {
            return $this->responses->refusedPage($views, 'listSavedViews', $report->name);
        }
        $view = $savedViewId === null ? null : ReportViews::find($views, $savedViewId);
        if ($savedViewId !== null && $view === null) {
            return $this->responses->shownRefusedPage(new ShownRefusal('notFound', 'This saved view was not found. It may have been deleted.'), $report->name);
        }
        $run = $askedRun?->answer();
        if ($run instanceof Refusal) {
            return $this->responses->refusedPage($run, 'readReportRun', $report->name);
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

        return new Response($this->pages->make('admin.reports.show', [
            'report' => $report,
            'forADay' => $forADay,
            'readsNow' => ReportWords::readsNow($report),
            'views' => $views,
            'view' => $view,
            'run' => $run,
            'done' => $done,
            'choices' => $choices,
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
