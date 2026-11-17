<?php

declare(strict_types=1);

namespace App\Jobs\Items;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Items\DonationReceipts;

/**
 * Sends the receipt of one line of a donation paid in full (docs/design.md PAY-18, MSG-2): pushed in the
 * transaction that paid it, so a payment rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs and as the link that stops a monthly donation is made. A receipt whose
 * transport cannot take it now throws, and the job is tried again; the notifier sends nothing twice for one
 * line.
 */
final class SendDonationReceipt extends QueuedJob
{
    /**
     * @param  string  $lineId  The public id of the line paid.
     * @param  string  $day  The day it was paid, `Y-m-d`.
     */
    public function __construct(
        public readonly string $lineId,
        public readonly string $day,
    ) {}

    /**
     * Send it.
     *
     * @param  DonationReceipts  $receipts  Sends it.
     */
    public function handle(DonationReceipts $receipts): void
    {
        $receipts->send($this->lineId, $this->day);
    }
}
