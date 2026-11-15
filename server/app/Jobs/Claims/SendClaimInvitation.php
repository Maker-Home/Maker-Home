<?php

declare(strict_types=1);

namespace App\Jobs\Claims;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Claims\ClaimInvitations;

/**
 * Sends one invitation to claim a record (docs/design.md MIG-4, W-72): the worker of an invitation an
 * admin made, alone or in a run. The link is made here, so its secret is never in the queue, and the
 * person is checked again, so one who has signed in or gone unseen since is sent nothing. A job run
 * again sends nothing more.
 */
final class SendClaimInvitation extends QueuedJob
{
    /**
     * @param  string  $invitationId  The invitation's public id.
     */
    public function __construct(public readonly string $invitationId) {}

    /**
     * Send it.
     *
     * @param  ClaimInvitations  $invitations  Sends it and records what was done.
     */
    public function handle(ClaimInvitations $invitations): void
    {
        $invitations->sendById($this->invitationId);
    }
}
