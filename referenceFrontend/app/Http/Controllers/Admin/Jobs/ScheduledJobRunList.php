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
 * The runs of scheduled jobs as they declare themselves (ADM-1, OPS-12), read a page at a time with the
 * query as the list's reader kept it.
 *
 * The scheduled job a person made, which the schedule's Runs sets, has no pill, so the page says it in a
 * line of its own. It has no search, no orders, no report and no stepping, since the operation takes no
 * search or order and the server has no report of it and no read of a run's neighbors.
 */
final readonly class ScheduledJobRunList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.jobs.runs';

    /** The operation that answers the list. */
    public const string OPERATION = 'listScheduledJobRuns';

    /** The filter the schedule's Runs sets: the scheduled job a person made. */
    public const string SCHEDULED_JOB = 'scheduledJobId';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration.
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
                ListFilter::text('job', 'Job')->shownFromStart(),
                ListFilter::record(self::SCHEDULED_JOB, 'Scheduled job', null)->setElsewhere(),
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
