<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/reports/{reportKey}/savedViews/{savedViewId}/edit`: the form that updates a saved view
 * (docs/design.md ADM-1, REP-3), a form's own page that the report's page opens in a modal. Its address
 * carries the group and the parameters the report's page was showing, the view's own or a run's asked
 * from it, which the form keeps and lists; the name is the view's, to keep or change. The API has no read
 * of one view, so the view is found among the caller's views of the report.
 */
final readonly class ShowChangeSavedView
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  ReportViews  $views  The caller's saved views.
     * @param  AdminAnswers  $answers  The refused page.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private ReportViews $views,
        private AdminAnswers $answers,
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
        $report = $this->api->readReport($reportKey);
        if ($report instanceof Refusal) {
            return $this->answers->refusedPage($report, 'readReport', 'Update view');
        }
        $views = $this->views->of($reportKey);
        if ($views instanceof Refusal) {
            return $this->answers->refusedPage($views, 'listSavedViews', 'Update view');
        }
        $view = ReportViews::find($views, $savedViewId);
        if ($view === null) {
            return $this->answers->shownRefusedPage(new ShownRefusal('notFound', 'This saved view was not found. It may have been deleted.'), 'Update view');
        }

        return new Response($this->pages->make('admin.reports.changeView', [
            'report' => $report,
            'view' => $view,
            'choices' => ReportChoices::ofQuery($request),
        ])->render());
    }
}
