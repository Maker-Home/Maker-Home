<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiPool;
use App\ApiClient\Area;
use App\ApiClient\Refusal;
use App\ApiClient\Report;
use App\ApiClient\ReportList;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/reports`: the catalogue of reports (REP-4, REP-1), as `listReports` answers
 * it for the caller: only the reports they may run. Each is listed by its name and what it shows, under
 * the area of its own permission, in the order of the areas, and leads to its page. Schedules leads to
 * the list of schedules, drawn disabled for a person who may not manage schedules.
 */
final readonly class ListReports
{
    /** The page's title. */
    public const string TITLE = 'Reports';

    /** The most reports a page of the catalogue holds: the largest the API gives. */
    public const int PAGE = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The refused page.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $pages,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $reports = self::every($this->pool, $this->pool->listReports(limit: self::PAGE)->answer());
        if ($reports instanceof Refusal) {
            return $this->responses->refusedPage($reports, 'listReports', self::TITLE);
        }

        return new Response($this->pages->make('admin.reports.index', [
            'areas' => self::byArea($reports),
        ])->render());
    }

    /**
     * Every report of the catalogue, from its first page on to its last; or the refusal of a page.
     *
     * @param  ApiPool  $pool  Reads the pages after the first.
     * @param  ReportList|Refusal  $first  The first page, as it was read, of {@see PAGE} reports.
     * @return list<Report>|Refusal
     */
    public static function every(ApiPool $pool, ReportList|Refusal $first): array|Refusal
    {
        $page = $first;
        $reports = [];
        while (! $page instanceof Refusal) {
            $reports = [...$reports, ...$page->items];
            if ($page->nextCursor === null) {
                return $reports;
            }
            $page = $pool->listReports(cursor: $page->nextCursor, limit: self::PAGE)->answer();
        }

        return $page;
    }

    /**
     * The reports under the area of each one's permission, the areas in their order and a permission of no
     * known area last; inside an area, as the catalogue lists them.
     *
     * @param  list<Report>  $reports  The reports.
     * @return list<array{heading: string, reports: list<Report>}>
     */
    public static function byArea(array $reports): array
    {
        $order = array_map(static fn (Area $area): string => $area->value, Area::cases());
        $grouped = [];
        foreach ($reports as $report) {
            $grouped[ReportWords::area($report->permission)->value ?? ''][] = $report;
        }
        uksort($grouped, static function (string $one, string $other) use ($order): int {
            $first = array_search($one, $order, true);
            $second = array_search($other, $order, true);

            return ($first === false ? PHP_INT_MAX : $first) <=> ($second === false ? PHP_INT_MAX : $second);
        });
        $areas = [];
        foreach ($grouped as $area => $listed) {
            $areas[] = ['heading' => ReportWords::areaHeading(Area::tryFrom($area)), 'reports' => $listed];
        }

        return $areas;
    }
}
