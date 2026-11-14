<?php

declare(strict_types=1);

namespace App\Jobs\Ledger;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Ledger\LedgerNotices;

/**
 * Sends one of the ledger's notices about one record (docs/design.md PAY-13, MSG-2): pushed by the ledger
 * in the transaction that wrote the record, so a change rolled back leaves no job, and run in the worker,
 * outside any transaction, as the notifier needs. A notice whose transport cannot take it now throws, and
 * the job is tried again; the notifier sends nothing twice for one record.
 */
final class SendLedgerNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see LedgerNotices}'s.
     * @param  string  $recordId  The public id of the invoice, payment or refund it is about.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $recordId,
    ) {}

    /**
     * Send it.
     *
     * @param  LedgerNotices  $notices  Sends it.
     */
    public function handle(LedgerNotices $notices): void
    {
        $notices->send($this->notice, $this->recordId);
    }
}
