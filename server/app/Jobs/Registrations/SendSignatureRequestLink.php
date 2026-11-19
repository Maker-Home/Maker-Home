<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Registrations\SignatureRequestNotices;

/**
 * Sends the link of one signature request by email (docs/design.md AGR-6, SEC-32): pushed in the
 * transaction that made the request, so a press rolled back leaves no job, and run in the worker, outside
 * any transaction, as the notifier needs. It carries the request's id alone, never an address or a secret.
 * Its link is made there, in the worker, and nowhere else, and nothing is sent for a request that no
 * longer stands.
 */
final class SendSignatureRequestLink extends QueuedJob
{
    /**
     * @param  string  $requestId  The public id of the request.
     */
    public function __construct(
        public readonly string $requestId,
    ) {}

    /**
     * Send it.
     *
     * @param  SignatureRequestNotices  $notices  Sends it.
     */
    public function handle(SignatureRequestNotices $notices): void
    {
        $notices->send($this->requestId);
    }
}
