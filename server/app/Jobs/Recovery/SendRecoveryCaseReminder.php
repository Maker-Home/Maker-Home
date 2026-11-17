<?php

declare(strict_types=1);

namespace App\Jobs\Recovery;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Recovery\RecoveryReminders;

/**
 * Send a reminder about a case of a failed payment, once, with a new link (docs/design.md PAY-26): pushed
 * when an admin sends one, and sent under the reminder's own origin, so it goes once. A case no longer
 * followed up sends nothing. It carries the case's id and the reminder's, and no link: the link is made as
 * it is sent.
 */
final class SendRecoveryCaseReminder extends QueuedJob
{
    /**
     * @param  string  $caseId  The case's public id.
     * @param  string  $reminderId  The reminder's own id.
     */
    public function __construct(public readonly string $caseId, public readonly string $reminderId) {}

    /**
     * Send it.
     *
     * @param  RecoveryReminders  $reminders  Sends it.
     */
    public function handle(RecoveryReminders $reminders): void
    {
        $reminders->send($this->caseId, $this->reminderId);
    }
}
