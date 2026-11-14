<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Illuminate\Queue\Events\JobProcessing;

/**
 * Whether the queued job a worker is working now has a try left after this one (docs/design.md NTF-6,
 * SLK-11): what tells a message that cannot be handed over now whether to wait for the job's next try or
 * to be given up and fall back, since a message first recorded on a job's last try would otherwise wait
 * for a try that never comes.
 *
 * One for each process. A worker tells it each job's attempt and the tries the job is allowed as the job
 * starts, and it forgets them as the job ends. Outside a queued job it knows nothing, and the caller
 * judges by other means.
 */
final class QueuedJobTries
{
    /** The attempt of the job being worked, counting from 1; null outside a job. */
    private ?int $attempt = null;

    /** The tries that job is allowed; null when it sets no bound, or outside a job. */
    private ?int $maxTries = null;

    /**
     * A worker starts a job: Laravel's event.
     *
     * @param  JobProcessing  $event  Laravel's event.
     */
    public function starting(JobProcessing $event): void
    {
        $maxTries = $event->job->maxTries();
        $this->start($event->job->attempts(), is_int($maxTries) ? $maxTries : null);
    }

    /**
     * A job starts.
     *
     * @param  int  $attempt  Its attempt, counting from 1.
     * @param  ?int  $maxTries  The tries it is allowed; null when it sets no bound.
     */
    public function start(int $attempt, ?int $maxTries): void
    {
        $this->attempt = $attempt;
        $this->maxTries = $maxTries;
    }

    /**
     * The job has ended, however it ended.
     */
    public function ended(): void
    {
        $this->attempt = null;
        $this->maxTries = null;
    }

    /**
     * Whether this is the last try of the job being worked: true only inside a job whose tries are bound
     * and spent with this one.
     */
    public function onLastTry(): bool
    {
        return $this->attempt !== null && $this->maxTries !== null && $this->attempt >= $this->maxTries;
    }
}
