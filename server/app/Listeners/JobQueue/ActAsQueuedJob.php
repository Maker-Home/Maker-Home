<?php

declare(strict_types=1);

namespace App\Listeners\JobQueue;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Enums\LogContextKey;
use App\Support\Audit\Actor;
use App\Support\JobQueue\QueuedJobFacts;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;

/**
 * Sets the actor of a job as a worker starts it, and forgets it as the job ends (docs/design.md AUD-4,
 * LOG-2): what a job writes is the system's doing, caused by the job, for the person who caused the job,
 * under the request id it was pushed with. One job's actor never carries into the next.
 *
 * A job pushed before the queue wrote its facts into payloads carries none, and runs as the system with
 * its Laravel name as the cause.
 */
final readonly class ActAsQueuedJob
{
    /**
     * @param  ActorContext  $actors  Who is acting.
     * @param  Repository  $context  Laravel's Context: the job being worked, for every log line.
     */
    public function __construct(
        private ActorContext $actors,
        private Repository $context,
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
        $facts = QueuedJobFacts::fromPayload($payload);
        $requestId = $facts->requestId ?? $this->context->get(LogContextKey::RequestId->value);
        $kind = $facts->kind ?? QueuedJobFacts::kindOf($event->job->resolveName());
        $this->context->add(LogContextKey::Job->value, $kind.($facts === null ? '' : ':'.$facts->id));
        $this->actors->actAs(new Actor(
            origin: ActorOrigin::Job,
            kind: ActorKind::System,
            credentialKind: CredentialKind::None,
            requestId: is_string($requestId) ? $requestId : null,
            forPersonId: $facts?->forPersonId,
            cause: 'queuedJob:'.$kind,
        ));
    }

    /**
     * A job has ended: done, released to be tried again, or failed for good.
     *
     * @param  JobProcessed|JobReleasedAfterException|JobFailed  $event  Laravel's event.
     */
    public function ended(JobProcessed|JobReleasedAfterException|JobFailed $event): void
    {
        $this->actors->forget();
        $this->context->forget(LogContextKey::Job->value);
    }
}
