<?php

declare(strict_types=1);

namespace App\Jobs\Purchases;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Purchases\PurchaseNotices;

/**
 * Tells the buyer of a purchase paid for what could not be given (docs/design.md PAY-2): pushed in the
 * transaction that recorded the payment, so a change rolled back leaves no job, and run in the worker,
 * outside any transaction, as the notifier needs. The notifier sends nothing twice for one purchase.
 */
final class SendPurchaseNotice extends QueuedJob
{
    /**
     * @param  string  $purchaseId  The purchase's public id.
     */
    public function __construct(
        public readonly string $purchaseId,
    ) {}

    /**
     * Send it.
     *
     * @param  PurchaseNotices  $notices  Sends it.
     */
    public function handle(PurchaseNotices $notices): void
    {
        $notices->sendUnfulfilled($this->purchaseId);
    }
}
