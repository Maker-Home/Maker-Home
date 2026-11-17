<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/reports/{reportKey}/savedViews`: the caller's saved views of a report (docs/design.md
 * ADM-1, REP-3), as `listSavedViews` answers them by the report's key, each a link that opens the report
 * with it; or, asked from an admin list whose report it is ({@see ListViews::LIST}), the list with its
 * filters. The page asking opens it in a modal; with script off it is a page of its own.
 */
final readonly class ShowSavedViews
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
     * @param  Request  $request  The request, with the address of the list it was asked from, if any.
     * @param  string  $reportKey  The report's key, from the path.
     */
    public function __invoke(Request $request, string $reportKey): Response
    {
        $report = $this->api->readReport($reportKey);
        if ($report instanceof Refusal) {
            return $this->answers->refusedPage($report, 'readReport', 'Saved views');
        }
        $views = $this->views->of($reportKey);
        if ($views instanceof Refusal) {
            return $this->answers->refusedPage($views, 'listSavedViews', 'Saved views');
        }

        return new Response($this->pages->make('admin.reports.views', ['report' => $report, 'views' => $views, 'list' => ListViews::listOf($request)])->render());
    }
}
