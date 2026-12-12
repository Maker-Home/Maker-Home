<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs/schedulable`: the jobs that may be put on a schedule (listSchedulableJobs,
 * docs/design.md OPS-12, D134), each with what it does and the parameters it declares, a page at a time
 * by the API's cursor. Each opens the form that schedules it or runs it now.
 */
final readonly class ListSchedulableJobs
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $cursor = QueryText::of($request, 'cursor');
        $list = $this->pool->listSchedulableJobs($cursor, returnTotalSize: true)->answer();
        $refused = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listSchedulableJobs') : null;

        return new Response($this->views->make('admin.jobs.schedulable', [
            'jobs' => $list instanceof Refusal ? [] : $list->items,
            'listRefusal' => $refused,
            'listPage' => $list instanceof Refusal ? null : $list,
            'previous' => $list instanceof Refusal || $list->previousCursor === null ? null : $this->urls->route('admin.jobs.schedulable', ['cursor' => $list->previousCursor]),
            'next' => $list instanceof Refusal || $list->nextCursor === null ? null : $this->urls->route('admin.jobs.schedulable', ['cursor' => $list->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.jobs.schedulable'),
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
