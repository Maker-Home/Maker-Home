<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/report-schedules/new`: a new schedule's page (docs/design.md REP-5, D317), a page that is its
 * form under the record head, which the list's New schedule leads to, with Back alone to the list and
 * Create: the report, one of the caller's saved views of it or none, how often, and a role or a chat
 * channel to send it to, from what {@see ScheduleChoices} offers. Its fields and Create are drawn disabled
 * where the person may not call `createReportSchedule`; the API still decides when the form is sent.
 */
final readonly class ShowCreateReportSchedule
{
    /**
     * @param  ScheduleChoices  $choices  What the form offers.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $pages  Blade.
     * @param  CurrentPerson  $access  Whether the person may make a schedule.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private ScheduleChoices $choices,
        private IdempotencyKeys $keys,
        private Factory $pages,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        $this->choices->ask();
        $reports = $this->choices->reports();

        return new Response($this->pages->make('admin.reports.newSchedule', [
            'reports' => $reports,
            'views' => $this->choices->views(is_array($reports) ? array_map(strval(...), array_keys($reports)) : []),
            'roles' => $this->choices->roles(),
            'transports' => $this->choices->transports(),
            'idempotencyKey' => $this->keys->forForm($request, CreateReportSchedule::FORM),
            'steps' => Steps::backAlone($this->urls->route('admin.reports.schedules.index'), ListReportSchedules::TITLE),
            'mayCreate' => $this->access->mayCall('createReportSchedule'),
        ])->render());
    }
}
