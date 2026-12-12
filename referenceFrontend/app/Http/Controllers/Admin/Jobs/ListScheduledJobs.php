<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ScheduledJob;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs`: the schedule (listScheduledJobs, docs/design.md OPS-12): the built-in jobs and the
 * jobs a person scheduled, each with its last run and last success, a page at a time by the API's
 * cursor. A job a person scheduled can be removed, after a confirm that names it, in place
 * (public/assets/parts.js): Remove redraws the schedule ({@see LIST}). What it left is said as the
 * notice; a refusal of it is drawn beside the job's Remove, or, where the job is no longer on the page,
 * as the notice. Its runs and the job queue are pages of their own.
 */
final readonly class ListScheduledJobs
{
    /** The part that holds the schedule, which Remove and the pager redraw. */
    public const string LIST = 'scheduleList';

    /** The query's field, and Remove's, that names the page of the schedule. */
    public const string CURSOR = 'cursor';

    /** The field of Remove's form that names the job, kept for the page a refusal comes back to. */
    public const string JOB = 'scheduledJobId';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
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
        $cursor = QueryText::of($request, self::CURSOR);
        $list = $this->pool->listScheduledJobs($cursor, returnTotalSize: true)->answer();
        $refused = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listScheduledJobs') : null;
        $refusal = $this->feedback->refusal();
        $refusedFor = $request->old(self::JOB);
        $onPage = $list instanceof Refusal ? [] : array_values(array_filter(array_map(static fn (ScheduledJob $job): ?string => $job->id, $list->items), 'is_string'));
        $besideRow = $refusal !== null && is_string($refusedFor) && in_array($refusedFor, $onPage, true) ? $refusedFor : null;

        return new Response($this->views->make('admin.jobs.index', [
            'jobs' => $list instanceof Refusal ? [] : $list->items,
            'listPage' => $list instanceof Refusal ? null : $list,
            'listRefusal' => $refused,
            'previous' => $list instanceof Refusal || $list->previousCursor === null ? null : $this->urls->route('admin.jobs', [self::CURSOR => $list->previousCursor]),
            'next' => $list instanceof Refusal || $list->nextCursor === null ? null : $this->urls->route('admin.jobs', [self::CURSOR => $list->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.jobs'),
            'cursor' => $cursor,
            'zone' => $this->time->zone(),
            'done' => $this->feedback->notice(),
            'refusal' => $besideRow === null ? $refusal : null,
            'rowRefusal' => $besideRow === null ? null : $refusal,
            'refusedFor' => $besideRow,
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
