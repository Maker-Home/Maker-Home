<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/reports/{reportKey}/saved-views/{savedViewId}/edit`: the form that updates a saved view
 * (docs/design.md ADM-1, REP-3), a form's own page that the report's page opens in a modal. Its address
 * carries the group and the parameters the report's page was showing, the view's own or a run's asked
 * from it, which the form keeps and lists; the name is the view's, to keep or change. The API has no read
 * of one view, so the view is found among the caller's views of the report.
 */
final readonly class ShowChangeSavedView
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ReportViews  $views  The caller's saved views.
     * @param  AdminResponses  $responses  The refused page.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ReportViews $views,
        private AdminResponses $responses,
        private Factory $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the group and the parameters in its query.
     * @param  string  $reportKey  The report's key, from the path.
     * @param  string  $savedViewId  The view's id, from the path.
     */
    public function __invoke(Request $request, string $reportKey, string $savedViewId): Response
    {
        $this->access->token();
        $report = $this->pool->readReport($reportKey)->answer();
        if ($report instanceof Refusal) {
            return $this->responses->refusedPage($report, 'readReport', 'Update view');
        }
        $views = $this->views->of($reportKey);
        if ($views instanceof Refusal) {
            return $this->responses->refusedPage($views, 'listSavedViews', 'Update view');
        }
        $view = ReportViews::find($views, $savedViewId);
        if ($view === null) {
            return $this->responses->shownRefusedPage(new ShownRefusal('notFound', 'This saved view was not found. It may have been deleted.'), 'Update view');
        }

        return new Response($this->pages->make('admin.reports.changeView', [
            'report' => $report,
            'view' => $view,
            'choices' => ReportChoices::ofQuery($request),
        ])->render());
    }
}
