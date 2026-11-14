<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\SignInPages\SignInAddressRequests;

/**
 * Sends the link that undoes a person's own change of sign-in address to the address the change
 * replaced (docs/design.md MEM-21, R95): pushed in the transaction that makes the change, so the undo is
 * owed exactly when the change is kept, and sent from the worker, where no transaction holds the message
 * back. The link is made here, so its secret is never in the queue, and a job tried again after a
 * failure makes and sends a new one: a crash between the change and its message never leaves the old
 * address without its undo.
 */
final class SendUndoAddressLink extends QueuedJob
{
    /**
     * @param  string  $changeId  The public id of the change of sign-in address the link undoes.
     */
    public function __construct(
        public readonly string $changeId,
    ) {}

    /**
     * Make and send the link.
     *
     * @param  SignInAddressRequests  $requests  Finds the change and sends its undo.
     */
    public function handle(SignInAddressRequests $requests): void
    {
        $requests->sendUndo($this->changeId);
    }
}
