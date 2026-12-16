<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/reports/{reportKey}/saved-views`: the caller's saved views of a report (docs/design.md
 * ADM-1, REP-3), as `listSavedViews` answers them by the report's key, each a link that opens the report
 * with it. The page asking opens it in a modal; with script off it is a page of its own.
 */
final readonly class ShowSavedViews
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
     * @param  string  $reportKey  The report's key, from the path.
     */
    public function __invoke(string $reportKey): Response
    {
        $this->access->token();
        $report = $this->pool->readReport($reportKey)->answer();
        if ($report instanceof Refusal) {
            return $this->responses->refusedPage($report, 'readReport', 'Saved views');
        }
        $views = $this->views->of($reportKey);
        if ($views instanceof Refusal) {
            return $this->responses->refusedPage($views, 'listSavedViews', 'Saved views');
        }

        return new Response($this->pages->make('admin.reports.views', ['report' => $report, 'views' => $views])->render());
    }
}
