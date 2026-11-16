<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Memberships\MembershipNotices;

/**
 * Sends one of the notices of a membership canceled or kept to every adult on its plan (docs/design.md MEM-9,
 * PAY-28, MSG-2): pushed in the transaction that caused it, so a change rolled back leaves no job, and run in
 * the worker, outside any transaction, as the notifier needs. A notice whose transport cannot take it now
 * throws, and the job is tried again; the notifier sends nothing twice for one cause.
 */
final class SendMembershipNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see MembershipNotices}'s.
     * @param  string  $membershipId  The public id of the membership it is about.
     * @param  string  $canceledAt  The moment the cancellation it is about was made.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $membershipId,
        public readonly string $canceledAt,
    ) {}

    /**
     * Send it.
     *
     * @param  MembershipNotices  $notices  Sends it.
     */
    public function handle(MembershipNotices $notices): void
    {
        $notices->send($this->notice, $this->membershipId, $this->canceledAt);
    }
}
