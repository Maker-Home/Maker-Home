<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Http\Resources\Jobs\JobQueueItem;
use App\Services\JobQueue\JobQueueItems;
use App\Support\JobQueue\QueueItem;
use App\Support\Refusal;

/**
 * Try a failed item of the job queue again (docs/design.md section 5.5): it waits in its queue from now,
 * with its attempts set back to none, and keeps its id.
 */
final readonly class RetryJobQueueItem
{
    /**
     * @param  JobQueueItems  $items  The items.
     */
    public function __construct(private JobQueueItems $items) {}

    /**
     * Try it again.
     *
     * @param  QueueItem  $jobQueueItemId  The item the path named.
     * @return JobQueueItem|Refusal A refusal with code `notFailed` for an item that is waiting or running,
     *                              or that another retry has just put back.
     */
    public function __invoke(QueueItem $jobQueueItemId): JobQueueItem|Refusal
    {
        $retried = $this->items->retry($jobQueueItemId);

        return $retried instanceof Refusal ? $retried : JobQueueItem::of($retried);
    }
}
