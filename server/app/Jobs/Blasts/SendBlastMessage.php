<?php

declare(strict_types=1);

namespace App\Jobs\Blasts;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Blasts\BlastHandOver;
use App\Support\Notifications\MessageNotYetSent;

/**
 * Hands one message of a blast's send to its transport (docs/design.md MSG-4, MSG-8, R101): queued by the
 * run that paces the send, in the transaction that recorded the message, and naming the message alone, so
 * no address, word or secret is in the queue. A try again hands the same message over under the same
 * idempotency key, and one handed over already is not handed over again.
 */
final class SendBlastMessage extends QueuedJob
{
    /**
     * @param  string  $messageId  The public id of the message, recorded and waiting.
     */
    public function __construct(
        public readonly string $messageId,
    ) {}

    /**
     * Hand it over.
     *
     * @param  BlastHandOver  $handOver  Hands it over.
     *
     * @throws MessageNotYetSent When it cannot be handed over now: the job is tried again.
     */
    public function handle(BlastHandOver $handOver): void
    {
        $handOver->handOver($this->messageId);
    }
}
