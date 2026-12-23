<?php

declare(strict_types=1);

namespace App\Jobs\JobQueue;

use App\Services\JobQueue\QueuePayloads;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The base of a job on the job queue (`reference/architecture.md`, AUD-4, LOG-2).
 *
 * A job is pushed with Laravel's dispatcher, which the pushing class takes by its constructor. The queue
 * is Laravel's on the database, on the default connection, so a job pushed inside a transaction is a row
 * of that transaction: it commits with the change, and a rolled-back change leaves no job. Its
 * constructor takes the job's data as typed, readonly properties; `handle()` takes its collaborators.
 *
 * What the queue gives every job ({@see QueuePayloads}): an id of its own from the system's random
 * source, the request id from Laravel's Context and the person who caused it, carried into the worker,
 * where what the job writes is audited as the system's doing for that person; and bounded attempts with
 * growing delays, after which it is a row of `failed_jobs` that a person can see and try again. A job
 * of this base keeps the same bounds, which it cannot widen.
 */
abstract class QueuedJob implements ShouldQueue
{
    use Queueable;

    /**
     * How many times the job is tried before it fails for good.
     */
    final public function tries(): int
    {
        return QueuePayloads::TRIES;
    }

    /**
     * The seconds to wait before each try after a failed one, growing.
     *
     * @return list<int>
     */
    final public function backoff(): array
    {
        return QueuePayloads::BACKOFF_SECONDS;
    }
}
