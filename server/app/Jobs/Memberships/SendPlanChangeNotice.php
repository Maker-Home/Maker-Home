<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Memberships\PlanChangeNotices;

/**
 * Sends the notice of a change of plan whose charge did not go through to the payer (docs/design.md MEM-7,
 * PAY-40, MSG-2): pushed in the transaction that marked the change failed, so a change rolled back leaves no
 * job, and run in the worker, outside any transaction, as the notifier needs. A notice whose transport cannot
 * take it now throws, and the job is tried again; the notifier sends nothing twice for one change.
 */
final class SendPlanChangeNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see PlanChangeNotices}'s.
     * @param  string  $planChangeId  The public id of the change it is about.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $planChangeId,
    ) {}

    /**
     * Send it.
     *
     * @param  PlanChangeNotices  $notices  Sends it.
     */
    public function handle(PlanChangeNotices $notices): void
    {
        $notices->send($this->notice, $this->planChangeId);
    }
}
