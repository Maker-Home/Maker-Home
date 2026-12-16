<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ReportSchedule;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\QueryText;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/report-schedules`: the reports sent on a schedule (docs/design.md REP-5), as
 * `listReportSchedules` answers them, the oldest first, a page at a time: the report, the saved view it
 * was made from, how often, to which role or destination, who made it, and whether it still sends, which
 * the API derives. The report, the view, the role and the transport are named from their own lists
 * ({@see ScheduleChoices}); the API names the maker by id alone, so the page says You, or links to the
 * person's page where the person may open it (`makerLinks`, by schedule, null where it leads nowhere). New schedule opens its form in a modal; Delete asks first.
 */
final readonly class ListReportSchedules
{
    /** The page's title. */
    public const string TITLE = 'Report schedules';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ScheduleChoices  $choices  The names of what a schedule points at.
     * @param  CurrentPerson  $access  Who is signed in, and what they may see.
     * @param  AdminResponses  $responses  The refused page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private ScheduleChoices $choices,
        private CurrentPerson $access,
        private AdminResponses $responses,
        private UrlGenerator $urls,
        private Factory $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = QueryText::of($request, 'cursor');
        $this->access->token();
        $schedules = $this->pool->listReportSchedules($cursor, returnTotalSize: true)->answer();
        if ($schedules instanceof Refusal) {
            return $this->responses->refusedPage($schedules, 'listReportSchedules', self::TITLE);
        }
        // Once the schedules are given, what they name, together: the reports, the views, the roles and the transports.
        $viewed = array_values(array_map(static fn (ReportSchedule $schedule): string => $schedule->reportKey, array_filter($schedules->items, static fn (ReportSchedule $schedule): bool => $schedule->savedViewId !== null)));
        $this->choices->ask();
        $this->choices->askViews($viewed);

        return new Response($this->pages->make('admin.reports.schedules', [
            'schedules' => $schedules->items,
            'reports' => $this->choices->reports(),
            'views' => $this->choices->views($viewed),
            'roles' => $this->choices->roles(),
            'transports' => $this->choices->transports(),
            'me' => $this->access->id(),
            'makerLinks' => $this->makerLinks($schedules->items),
            'listPage' => $schedules,
            'previous' => $schedules->previousCursor === null ? null : $this->urls->route('admin.reports.schedules.index', ['cursor' => $schedules->previousCursor]),
            'next' => $schedules->nextCursor === null ? null : $this->urls->route('admin.reports.schedules.index', ['cursor' => $schedules->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.reports.schedules.index'),
        ])->render());
    }

    /**
     * The page of each schedule's maker, where the signed-in person may open people's pages.
     *
     * @param  list<ReportSchedule>  $schedules  The schedules of this page.
     * @return array<string, ?string> Each schedule's id, with its maker's page, or null where it leads nowhere.
     */
    private function makerLinks(array $schedules): array
    {
        $links = [];
        foreach ($schedules as $schedule) {
            $links[$schedule->id] = $schedule->madeBy !== null && $this->access->mayOpenPerson($schedule->madeBy)
                ? $this->urls->route('admin.people.show', ['personId' => $schedule->madeBy])
                : null;
        }

        return $links;
    }
}
