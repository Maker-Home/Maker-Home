<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/reportSchedules/new`: the new schedule's form (docs/design.md REP-5), a form's own page that
 * the list of schedules opens in a modal: the report, one of the caller's saved views of it or none, how
 * often, and a role or a chat channel to send it to, from what {@see ScheduleChoices} offers.
 */
final readonly class ShowCreateReportSchedule
{
    /**
     * @param  ScheduleChoices  $choices  What the form offers.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private ScheduleChoices $choices,
        private IdempotencyKeys $keys,
        private Factory $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        $reports = $this->choices->reports();

        return new Response($this->pages->make('admin.reports.newSchedule', [
            'reports' => $reports,
            'views' => $this->choices->views(is_array($reports) ? array_map(strval(...), array_keys($reports)) : []),
            'roles' => $this->choices->roles(),
            'transports' => $this->choices->transports(),
            'idempotencyKey' => $this->keys->forForm($request, CreateReportSchedule::FORM),
        ])->render());
    }
}
