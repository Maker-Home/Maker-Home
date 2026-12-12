<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Http\Requests\System\ListJobQueueItemsRequest;
use App\Http\Resources\Jobs\JobQueueItem;
use App\Http\Resources\Jobs\JobQueueItemList;
use App\Services\JobQueue\JobQueueItems;
use App\Support\Refusal;

/**
 * List the items of the job queue (docs/design.md section 5.5, OPS-4): the work that follows from
 * something that happened, such as delivering a hook, sending a message or processing an incoming
 * webhook. The failed items come first, and stay visible until they are tried again, then the items
 * waiting or being worked.
 */
final readonly class ListJobQueueItems
{
    /**
     * @param  JobQueueItems  $items  The items.
     */
    public function __construct(private JobQueueItems $items) {}

    /**
     * One page of them.
     *
     * @param  ListJobQueueItemsRequest  $request  The filters and the page.
     * @return JobQueueItemList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListJobQueueItemsRequest $request): JobQueueItemList|Refusal
    {
        $page = $this->items->page($request->state(), $request->type(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new JobQueueItemList(array_map(JobQueueItem::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
