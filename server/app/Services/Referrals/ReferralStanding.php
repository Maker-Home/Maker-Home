<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Enums\Referrals\ReferralStatus;
use App\Models\Referrals\Referral;
use App\Support\Referrals\ReferralStandingView;

/**
 * Where referrals stand now (docs/design.md REF-3, REF-4, P6): the one place a referral's status, why it
 * earned nothing, the day it qualifies and the reward it gave are worked out, at each read and never stored.
 * Every list and record that answers a referral asks it here, for a page at once in a fixed number of
 * statements. Until referrals are settled and rewarded, every referral is pending, with no detail, no day
 * it qualifies and no reward.
 */
final readonly class ReferralStanding
{
    /**
     * Where each of some referrals stands now.
     *
     * @param  list<Referral>  $referrals  The referrals.
     * @return array<int, ReferralStandingView> By the referrals' row keys, every one given.
     */
    public function of(array $referrals): array
    {
        $views = [];
        foreach ($referrals as $referral) {
            $views[$referral->id] = new ReferralStandingView(ReferralStatus::Pending);
        }

        return $views;
    }
}
