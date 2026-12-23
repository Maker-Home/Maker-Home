<?php

declare(strict_types=1);

namespace App\Enums\JobQueue;

/**
 * Where an item of the job queue stands.
 *
 * No item is ever answered as `done`, since a job leaves the job queue when it is done, and a list filtered
 * by it is empty.
 */
enum JobQueueItemState: string
{
    /** On the job queue, for its first attempt or after a failed one, until its next attempt is due. */
    case Waiting = 'waiting';

    /** Taken by a worker. */
    case Running = 'running';

    /** Done, and so off the job queue. */
    case Done = 'done';

    /** Failed for good, until it is tried again. */
    case Failed = 'failed';
}
