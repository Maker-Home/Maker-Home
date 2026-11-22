<?php

declare(strict_types=1);

namespace App\Enums\Referrals;

/**
 * Where a referral stands (docs/design.md REF-3, REF-4): worked out at each read from the referral, the
 * membership the join opened and its payments, and never kept.
 */
enum ReferralStatus: string
{
    /** The new member has not yet stayed long enough, and nothing has ended the referral. */
    case Pending = 'pending';

    /** The referring member was given the reward. */
    case Rewarded = 'rewarded';

    /** The referral ended with no reward: the membership lapsed, ended or was refunded first, or the referral was settled without one. */
    case NoReward = 'noReward';
}
