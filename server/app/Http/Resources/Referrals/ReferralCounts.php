<?php

declare(strict_types=1);

namespace App\Http\Resources\Referrals;

use App\Enums\Referrals\ReferralState;
use App\Support\Contract\Example;
use App\Support\Referrals\PersonReferralDetails;

/**
 * How many of the referrals a person made stand each way now, as the API gives it on their record
 * (REF-4): worked out at each read.
 */
#[Example(['pending' => 1, 'rewarded' => 2, 'noReward' => 0])]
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
        return new self($facts->counts[ReferralState::Pending->value] ?? 0, $facts->counts[ReferralState::Rewarded->value] ?? 0, $facts->counts[ReferralState::NoReward->value] ?? 0);
    }
}
