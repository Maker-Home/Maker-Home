<?php

declare(strict_types=1);

namespace App\Jobs\Referrals;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Referrals\ReferralNotices;

/**
 * Tells the referring member of the reward a referral gave them (docs/design.md REF-4, MSG-2): pushed in the
 * transaction that settled the referral, so a settling rolled back leaves no job, and run in the worker,
 * outside any transaction, as the notifier needs. A notice whose transport cannot take it now throws, and the
 * job is tried again; the notifier sends nothing twice for one referral.
 */
final class SendReferralRewardNotice extends QueuedJob
{
    /**
     * @param  string  $referralId  The public id of the referral it is about.
     */
    public function __construct(public readonly string $referralId) {}

    /**
     * Send it.
     *
     * @param  ReferralNotices  $notices  Sends it.
     */
    public function handle(ReferralNotices $notices): void
    {
        $notices->send($this->referralId);
    }
}
