<?php

declare(strict_types=1);

namespace App\Enums\Referrals;

/**
 * How a referral was settled (docs/design.md REF-3, REF-4): written once, when the daily job decides it,
 * and never changed.
 */
enum ReferralSettlement: string
{
    /** The referring member was given the reward. */
    case Rewarded = 'rewarded';

    /** The two people shared a plan or a household, so nothing was given. */
    case SamePlan = 'samePlan';

    /** The referring member's membership did not renew, so no free months could be given. */
    case ReferrerNotRenewing = 'referrerNotRenewing';

    /** The referring member was not in good standing or grace, so nothing was given. */
    case ReferrerNotMember = 'referrerNotMember';
}
