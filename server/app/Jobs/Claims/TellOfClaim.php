<?php

declare(strict_types=1);

namespace App\Jobs\Claims;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Claims\ClaimNotices;

/**
 * Tells a person their record was claimed, on every channel they have, where it holds a saved payment
 * method or a role (docs/design.md NTF-9, W-72). The claim pushes it in its transaction, since the
 * notifier sends outside one; a job run twice tells once, the claim's link being its origin.
 */
final class TellOfClaim extends QueuedJob
{
    /**
     * @param  string  $personId  The person's public id.
     * @param  string  $linkId  The public id of the claim's link that made the claim.
     */
    public function __construct(
        public readonly string $personId,
        public readonly string $linkId,
    ) {}

    /**
     * Tell them, where there is something to tell.
     *
     * @param  ClaimNotices  $notices  Tells them.
     */
    public function handle(ClaimNotices $notices): void
    {
        $notices->tellOf($this->personId, $this->linkId);
    }
}
