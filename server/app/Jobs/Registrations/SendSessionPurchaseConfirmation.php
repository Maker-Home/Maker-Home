<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Registrations\SessionPurchaseNotices;

/**
 * Sends the confirmation of seats a buyer nobody signed in bought (docs/design.md EVT-4, SEC-14), pushed
 * in the transaction that completed the purchase, so a completion rolled back tells nobody. Its payload is
 * the purchase's public id alone: the links and the address are read in the worker.
 */
final class SendSessionPurchaseConfirmation extends QueuedJob
{
    /**
     * @param  string  $purchaseId  The public id of the purchase.
     */
    public function __construct(
        public readonly string $purchaseId,
    ) {}

    /**
     * Send it.
     *
     * @param  SessionPurchaseNotices  $notices  Sends it.
     */
    public function handle(SessionPurchaseNotices $notices): void
    {
        $notices->send($this->purchaseId);
    }
}
