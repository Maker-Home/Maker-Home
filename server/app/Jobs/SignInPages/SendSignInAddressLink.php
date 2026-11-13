<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\SignInPages\SignInAddressRequests;

/**
 * Sends the link that confirms a new sign-in address, to that address (docs/design.md MEM-21): pushed in
 * the transaction that asks for the change, so the link goes exactly when the request is kept, and sent
 * from the worker, where no transaction holds the message back. The link is made here, so its secret
 * is never in the queue.
 */
final class SendSignInAddressLink extends QueuedJob
{
    /**
     * @param  string  $personId  The public id of the person whose address is to change.
     * @param  string  $newAddress  The new address.
     * @param  ?string  $checkId  The public id of the ID check, for a change made for them.
     * @param  ?string  $signInSessionId  The public id of the sign-in session, for their own change.
     */
    public function __construct(
        public readonly string $personId,
        public readonly string $newAddress,
        public readonly ?string $checkId,
        public readonly ?string $signInSessionId,
    ) {}

    /**
     * Make and send the link.
     *
     * @param  SignInAddressRequests  $requests  Finds what the job names and sends the link.
     */
    public function handle(SignInAddressRequests $requests): void
    {
        $requests->send($this->personId, $this->newAddress, $this->checkId, $this->signInSessionId);
    }
}
