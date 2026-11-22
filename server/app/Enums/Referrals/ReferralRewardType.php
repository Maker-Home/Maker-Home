<?php

declare(strict_types=1);

namespace App\Enums\Referrals;

/**
 * The type of reward a referral gives the referring member (docs/design.md REF-2): never cash.
 */
enum ReferralRewardType: string
{
    /** Free months, each covering one renewal of the referring member's membership. */
    case FreeMonths = 'freeMonths';

    /** Credit on the referring member's account, spent on what they owe. */
    case Credit = 'credit';
}
