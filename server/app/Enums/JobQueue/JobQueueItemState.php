<?php

declare(strict_types=1);

namespace App\Enums\JobQueue;

/**
 * Where an item of the job queue stands (the contract's `jobQueueItem.state`).
 *
 * Laravel deletes a job from its queue when it is done, so no item is ever answered as `done`: the
 * value is the contract's, and a list filtered by it is empty.
 */
enum JobQueueItemState: string
{
    /** In the queue, for its first attempt or after a failed one, until its next attempt is due. */
    case Waiting = 'waiting';

    /** Taken by a worker. */
    case Running = 'running';

    /** Done. Laravel keeps no row of it. */
    case Done = 'done';

    /** Failed for good, a row of `failed_jobs`, until it is tried again. */
    case Failed = 'failed';
}
