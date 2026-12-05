<?php

declare(strict_types=1);

namespace App\Jobs\People;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\People\AffiliationNotices;

/**
 * Sends the notice before an affiliation for a lower price runs out to the person who holds it (docs/design.md
 * MEM-23, MSG-2), once the transaction that claimed it has committed, since the notifier refuses inside
 * one. Its reason is checked as it is sent.
 */
final class SendAffiliationNotice extends QueuedJob
{
    /**
     * @param  string  $affiliationId  The public id of the affiliation.
     */
    public function __construct(
        public readonly string $affiliationId,
    ) {}

    /**
     * Send it.
     *
     * @param  AffiliationNotices  $notices  Sends it.
     */
    public function handle(AffiliationNotices $notices): void
    {
        $notices->send($this->affiliationId);
    }
}
