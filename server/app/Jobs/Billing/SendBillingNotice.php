<?php

declare(strict_types=1);

namespace App\Jobs\Billing;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Billing\BillingNotices;

/**
 * Sends one of the billing schedule's notices ahead of a renewal (docs/design.md PAY-20, MSG-2), once the
 * transaction that claimed it has committed, since the notifier refuses inside one. Its reason is checked
 * as it is sent.
 */
final class SendBillingNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see BillingNotices}'s.
     * @param  string  $subjectId  The public id of the membership that renews, of the saved card, or of the payer with none that can be charged.
     * @param  string  $renewsOn  The day it renews, `Y-m-d`.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $subjectId,
        public readonly string $renewsOn,
    ) {}

    /**
     * Send it.
     *
     * @param  BillingNotices  $notices  Sends it.
     */
    public function handle(BillingNotices $notices): void
    {
        $notices->send($this->notice, $this->subjectId, $this->renewsOn);
    }
}
