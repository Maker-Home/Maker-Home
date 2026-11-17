<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Memberships\PlanPeopleNotices;

/**
 * Sends one of the notices of a plan's other people (docs/design.md MEM-2, D271, MSG-2): an invitation to the
 * address invited, its answer to the payer, or a person's taking off to that person. Pushed in the
 * transaction that caused it, so a change rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. An invitation's link is made there, in the worker, and nowhere else.
 */
final class SendPlanPeopleNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see PlanPeopleNotices}'s.
     * @param  string  $recordId  The public id of the invitation it is about, or for a taking off of the membership.
     * @param  string  $cause  What it follows from, so each is told once: the moment an invitation as it was last sent runs out, or the person taken off with the day.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $recordId,
        public readonly string $cause,
    ) {}

    /**
     * Send it.
     *
     * @param  PlanPeopleNotices  $notices  Sends it.
     */
    public function handle(PlanPeopleNotices $notices): void
    {
        $notices->send($this->notice, $this->recordId, $this->cause);
    }
}
