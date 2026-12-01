<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ScheduledJobRunList as Runs;
use App\ApiClient\ScheduledJobRunState;
use App\Support\Admin\JobWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The runs of scheduled tasks as they declare themselves (docs/design.md ADM-1, OPS-12,
 * listScheduledJobRuns): where a run stands, in the words its rows read ({@see JobWords}), and its task,
 * by its key as text, both shown from the start; and the scheduled task a person made, which the schedule's
 * Runs sets, so it has no pill and the page says it in a line of its own. It has no search, no orders, no
 * report and no stepping, since the operation takes no search or order and the server has no report of it
 * and no read of a run's neighbors. The contract names no permission on any of its filters. Its built-in
 * views are each status: Running, Succeeded and Failed. It asks the API for a page of the list with the
 * query as the list's reader kept it.
 */
final readonly class ScheduledJobRunList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.jobs.runs';

    /** The operation that answers the list. */
    public const string OPERATION = 'listScheduledJobRuns';

    /** The filter the schedule's Runs sets: the scheduled task a person made. */
    public const string SCHEDULED_JOB = 'scheduledJobId';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminJobsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        $views = [];
        foreach (ScheduledJobRunState::cases() as $state) {
            $states[$state->value] = JobWords::runState($state);
            $views[] = new BuiltInView(JobWords::runState($state), ['state' => $state->value]);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
                ListFilter::text('job', 'Task')->shownFromStart(),
                ListFilter::record(self::SCHEDULED_JOB, 'Scheduled task', null)->setElsewhere(),
            ],
            views: $views,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Runs|Refusal
    {
        return $this->pool->listScheduledJobRuns(
            job: $query->get('job'),
            scheduledJobId: $query->get(self::SCHEDULED_JOB),
            state: ScheduledJobRunState::tryFrom($query->get('state') ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
