<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Memberships\FreeMonthNotices;

/**
 * Tells the payer of a membership of the free months an admin gave it (docs/design.md PAY-73, MSG-2): pushed in
 * the transaction of the giving, so a giving rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. A notice whose transport cannot take it now throws, and the job is tried
 * again; the notifier sends nothing twice for one grant.
 */
final class SendFreeMonthsNotice extends QueuedJob
{
    /**
     * @param  string  $grantId  The public id of the grant it is about.
     */
    public function __construct(public readonly string $grantId) {}

    /**
     * Send it.
     *
     * @param  FreeMonthNotices  $notices  Sends it.
     */
    public function handle(FreeMonthNotices $notices): void
    {
        $notices->send($this->grantId);
    }
}
