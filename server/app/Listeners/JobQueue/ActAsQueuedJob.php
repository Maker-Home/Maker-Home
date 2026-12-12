<?php

declare(strict_types=1);

namespace App\Listeners\JobQueue;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Support\Audit\Actor;
use App\Support\JobQueue\QueuedJobDetails;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Psr\Log\LoggerInterface;

/**
 * Sets the actor of a job as a worker starts it, and forgets it as the job ends (docs/design.md AUD-4,
 * LOG-2): what a job writes is the system's doing, caused by the job, for the person who caused the job,
 * under the request id it was pushed with, through the first-party frontend that request came through,
 * so a link the job causes lands there (API-13). One job's actor never carries into the next.
 *
 * A job pushed before the queue wrote its facts into payloads carries none, and runs as the system with
 * its Laravel name as the cause.
 *
 * Each job's start is a log line at debug and its end one at info, with how it ended: done, released to
 * be tried again, or failed for good (LOG-1). Both carry the job in Laravel's Context.
 */
final readonly class ActAsQueuedJob
{
    /**
     * @param  ActorContext  $actors  Who is acting.
     * @param  Repository  $context  Laravel's Context: the job being worked, for every log line.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ActorContext $actors,
        private Repository $context,
        private LoggerInterface $log,
    ) {}

    /**
     * A worker starts a job.
     *
     * @param  JobProcessing  $event  Laravel's event.
     */
    public function starting(JobProcessing $event): void
    {
        /** @var array<array-key, mixed> $payload */
        $payload = $event->job->payload();
        $details = QueuedJobDetails::fromPayload($payload);
        $requestId = $details->requestId ?? $this->context->get(LogContextKey::RequestId->value);
        $type = $details->type ?? QueuedJobDetails::typeOf($event->job->resolveName());
        $this->context->add(LogContextKey::Job->value, $type.($details === null ? '' : ':'.$details->id));
        $this->actors->actAs(new Actor(
            origin: ActorOrigin::Job,
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: is_string($requestId) ? $requestId : null,
            forPersonId: $details?->forPersonId,
            cause: 'queuedJob:'.$type,
            frontendKeyId: $details?->frontendKeyId,
            frontendOrigin: $details?->frontendOrigin,
        ));
        $this->log->debug('Queued job started', ['attempt' => $event->job->attempts()]);
    }

    /**
     * A job has ended: done, released to be tried again, or failed for good.
     *
     * @param  JobProcessed|JobReleasedAfterException|JobFailed  $event  Laravel's event.
     */
    public function ended(JobProcessed|JobReleasedAfterException|JobFailed $event): void
    {
        $this->log->info('Queued job ended', [
            'outcome' => match (true) {
                $event instanceof JobProcessed => 'done',
                $event instanceof JobReleasedAfterException => 'released',
                default => 'failed',
            },
            'attempt' => $event->job->attempts(),
        ]);
        $this->actors->forget();
        $this->context->forget(LogContextKey::Job->value);
    }
}
