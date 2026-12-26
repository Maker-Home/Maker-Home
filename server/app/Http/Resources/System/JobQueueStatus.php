<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * How the job queue is doing, as the API gives it (OPS-4, `docs/reference/architecture.md`).
 */
#[Example(['waitingCount' => 3, 'failedCount' => 0, 'oldestWaitingSince' => null, 'stuck' => false])]
final readonly class JobQueueStatus
{
    /**
     * @param  int  $waitingCount  The items waiting that no worker has taken: every item not claimed, and every claim whose worker has stopped holding it; the same items the health address reads.
     * @param  int  $failedCount  The items that failed for good.
     * @param  ?\DateTimeInterface  $oldestWaitingSince  Since when the item due longest among those waiting, on a part of the job queue no worker takes from, has been due; null where none is.
     * @param  bool  $stuck  Whether that wait is longer than its setting allows, as the health address decides it; only ever true while waitingCount is more than 0.
     */
    public function __construct(
        public int $waitingCount,
        public int $failedCount,
        public ?\DateTimeInterface $oldestWaitingSince,
        public bool $stuck,
    ) {}
}
