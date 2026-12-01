<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiPool;
use App\ApiClient\JobQueueItemList;
use App\ApiClient\JobQueueItemState;
use App\ApiClient\Refusal;
use App\Support\Admin\JobWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The background tasks as they declare themselves (docs/design.md ADM-1, OPS-4, listJobQueueItems): where
 * a task stands, in the words its rows read ({@see JobWords}), and its type, as text, both shown from the
 * start. It has no search, no orders, no report and no stepping, since the operation takes no search or
 * order and the server has no report of it and no read of a task's neighbors. The contract names no
 * permission on any of its filters. Its built-in views are each status: Waiting, Running, Done and Failed.
 * It asks the API for a page of the list with the query as the list's reader kept it.
 */
final readonly class JobQueueList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.jobs.queue';

    /** The operation that answers the list. */
    public const string OPERATION = 'listJobQueueItems';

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
        foreach (JobQueueItemState::cases() as $state) {
            $states[$state->value] = JobWords::queueState($state);
            $views[] = new BuiltInView(JobWords::queueState($state), ['state' => $state->value]);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice('state', 'Status', $states)->shownFromStart(),
                ListFilter::text('type', 'Task type')->shownFromStart(),
            ],
            views: $views,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): JobQueueItemList|Refusal
    {
        return $this->pool->listJobQueueItems(
            state: JobQueueItemState::tryFrom($query->get('state') ?? ''),
            type: $query->get('type'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
