<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/reports/{reportKey}/savedViews/new`: the form that saves a view of a report (docs/design.md
 * ADM-1, REP-3), a form's own page that the report's page opens in a modal. Its address carries the group
 * and the parameters the report's page was showing ({@see ReportChoices::query()}), which the form keeps
 * and lists, so the person names what they see, and, from an admin list, the list's address to go back to
 * ({@see ListViews::LIST}). It reads the report, to say each in its words.
 */
final readonly class ShowSaveView
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  AdminAnswers  $answers  The refused page.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private AdminAnswers $answers,
        private Factory $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the group and the parameters in its query.
     * @param  string  $reportKey  The report's key, from the path.
     */
    public function __invoke(Request $request, string $reportKey): Response
    {
        $report = $this->api->readReport($reportKey);
        if ($report instanceof Refusal) {
            return $this->answers->refusedPage($report, 'readReport', 'Save view');
        }

        return new Response($this->pages->make('admin.reports.saveView', [
            'report' => $report,
            'choices' => ReportChoices::ofQuery($request),
            'list' => ListViews::listOf($request),
            'idempotencyKey' => $this->keys->forForm($request, CreateSavedView::FORM),
        ])->render());
    }
}
