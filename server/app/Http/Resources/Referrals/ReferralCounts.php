<?php

declare(strict_types=1);

namespace App\Http\Resources\Referrals;

use App\Enums\Referrals\ReferralStatus;
use App\Support\Referrals\PersonReferralDetails;

/**
 * How many of the referrals a person made stand each way now, as the API gives it on their record
 * (docs/design.md REF-4): worked out at each read.
 */
final readonly class ReferralCounts
{
    /**
     * @param  int  $pending  How many are pending.
     * @param  int  $rewarded  How many gave them a reward.
     * @param  int  $noReward  How many ended with no reward.
     */
    public function __construct(
        public int $pending,
        public int $rewarded,
        public int $noReward,
    ) {}

    /**
     * The counts of a person's referrals.
     *
     * @param  PersonReferralDetails  $facts  What their record says of their referrals.
     */
    public static function of(PersonReferralDetails $facts): self
    {
        return new self($facts->counts[ReferralStatus::Pending->value] ?? 0, $facts->counts[ReferralStatus::Rewarded->value] ?? 0, $facts->counts[ReferralStatus::NoReward->value] ?? 0);
    }
}
