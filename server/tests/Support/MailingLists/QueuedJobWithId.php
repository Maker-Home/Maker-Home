<?php

declare(strict_types=1);

namespace Tests\Support\MailingLists;

use Illuminate\Queue\Jobs\FakeJob;

/**
 * A queued job's place on the queue, with an id of its own, for a test that runs a job's `handle()` as a
 * worker would: the job reads its own id from it, as it reads it from the queue in a worker.
 */
final class QueuedJobWithId extends FakeJob
{
    /**
     * @param  string  $id  The job's id.
     */
    public function __construct(private readonly string $id) {}

    /**
     * The job's payload as the queue keeps it, holding its id.
     */
    #[\Override]
    public function getRawBody(): string
    {
        return json_encode(['uuid' => $this->id], JSON_THROW_ON_ERROR);
    }
}
