<?php

declare(strict_types=1);

namespace App\Services\JobQueue;

use App\Contracts\ActorContext;
use App\Enums\LogContextKey;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\PublicIdGenerator;
use Illuminate\Log\Context\Repository;

/**
 * What the queue writes into every job's payload as it is pushed (docs/design.md section 5.5, AUD-4,
 * LOG-2): the hook the job queue's service provider gives Laravel's `Queue::createPayloadUsing()`.
 *
 * Every job gets its block of facts ({@see QueuedJobDetails}): an id of its own from the system's random
 * source, which is the item's id in the API and stays with it through a failure and a retry; its type;
 * the request id from Laravel's Context; and the person who caused it and the first-party frontend the
 * call came through, from the actor acting as it is pushed. A job that sets no bounds of its own is given the queue's: five attempts, with delays that
 * grow from ten seconds to half an hour, so no job is tried without end.
 *
 * The application keeps this class for the life of a process, so Laravel's Context is asked for at each
 * payload and never kept: a worker is given a new Context for each job it takes, and a job pushed from
 * inside one names the request of that job.
 */
final readonly class QueuePayloads
{
    /** How many attempts a job gets. */
    public const int TRIES = 5;

    /** The delays, in seconds, before each attempt after a failed one. */
    public const array BACKOFF_SECONDS = [10, 60, 300, 1800];

    /**
     * @param  PublicIdGenerator  $ids  Makes each item's id.
     * @param  ActorContext  $actors  Who is acting as the job is pushed.
     * @param  \Closure(): Repository  $context  Laravel's Context as it stands now, which holds the request id.
     */
    public function __construct(
        private PublicIdGenerator $ids,
        private ActorContext $actors,
        private \Closure $context,
    ) {}

    /**
     * The fields to merge into a payload Laravel is making.
     *
     * @param  array<string, mixed>  $payload  The payload so far.
     * @return array<string, mixed>
     */
    public function additions(array $payload): array
    {
        $actor = $this->actors->current();
        $requestId = ($this->context)()->get(LogContextKey::RequestId->value);
        $displayName = is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'unknown';
        $additions = [
            QueuedJobDetails::PAYLOAD_KEY => (new QueuedJobDetails(
                $this->ids->next()->value,
                QueuedJobDetails::typeOf($displayName),
                is_string($requestId) ? $requestId : null,
                $actor->personId ?? $actor?->forPersonId,
                null,
                frontendKeyId: $actor?->frontendKeyId,
                frontendOrigin: $actor?->frontendOrigin,
            ))->toArray(),
        ];
        if (($payload['maxTries'] ?? null) === null) {
            $additions['maxTries'] = self::TRIES;
        }
        if (($payload['backoff'] ?? null) === null) {
            $additions['backoff'] = implode(',', self::BACKOFF_SECONDS);
        }

        return $additions;
    }
}
