<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

/**
 * One page of the items of the job queue (docs/design.md section 5.5, API-5).
 */
final readonly class JobQueueItemList
{
    /**
     * @param  list<JobQueueItem>  $items  The failed items, the newest first, then the queue in its order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
