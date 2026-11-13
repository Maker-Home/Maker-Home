<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ScheduledJobRunStatus;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs/runs`: every run of a scheduled job, with its status, process, host, start and end
 * (listScheduledJobRuns, docs/design.md OPS-12), filtered by the job's key, by the job a person
 * scheduled and by status, a page at a time by the API's cursor. Runs older than a week are purged by
 * the server.
 */
final readonly class ListScheduledJobRuns
{
    /** The query's filters, as the operation names them. */
    public const array FILTERS = ['job', 'scheduledJobId', 'status'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $filters = QueryText::all($request, self::FILTERS);
        $cursor = QueryText::of($request, 'cursor');
        $list = $this->api->listScheduledJobRuns(
            $filters['job'] ?? null,
            $filters['scheduledJobId'] ?? null,
            ScheduledJobRunStatus::tryFrom($filters['status'] ?? ''),
            $cursor,
        );
        $refused = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listScheduledJobRuns') : null;

        return new Response($this->views->make('admin.jobs.runs', [
            'runs' => $list instanceof Refusal ? [] : $list->items,
            'filters' => $filters,
            'statuses' => ScheduledJobRunStatus::cases(),
            'listRefusal' => $refused,
            'next' => $list instanceof Refusal || $list->nextCursor === null ? null : $this->urls->route('admin.jobs.runs', [...$filters, 'cursor' => $list->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.jobs.runs', $filters),
            'zone' => $this->time->zone(),
        ])->render(), $refused === null ? 200 : SystemScreenAnswers::status($refused));
    }
}
