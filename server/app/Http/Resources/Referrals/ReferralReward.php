<?php

declare(strict_types=1);

namespace App\Http\Resources\Referrals;

use App\Enums\Referrals\ReferralRewardType;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Referrals\ReferralReward as RewardView;

/**
 * The reward a referral gave the referring member, as the API gives it (REF-2, REF-4): free
 * months, by the grant that gave them, or credit, by the credit given. Never cash.
 */
#[Example(['type' => 'freeMonths', 'months' => 1, 'freeMonthGrantId' => 'Lt4wQ9zN', 'membershipId' => 'Jx4pS9mC', 'creditId' => null])]
final readonly class ReferralReward
{
    /**
     * @param  ReferralRewardType  $type  Which reward it was.
     * @param  ?int  $months  How many free months it gave; null for credit.
     * @param  ?Money  $amount  How much credit it gave; null for free months.
     * @param  ?PublicId  $freeMonthGrantId  The grant of free months it made, which the referring member's membership lists; null for credit.
     * @param  ?PublicId  $membershipId  The referring member's membership the free months were given to, whose page lists the grant; null for credit.
     * @param  ?PublicId  $creditId  The credit it gave, which the referring member's account shows; null for free months.
     */
    public function __construct(
        public ReferralRewardType $type,
        public ?int $months,
        public ?Money $amount,
        public ?PublicId $freeMonthGrantId,
        public ?PublicId $membershipId,
        public ?PublicId $creditId,
    ) {}

    /**
     * The answer for a reward; null for none.
     *
     * @param  ?RewardView  $reward  The reward.
     */
    public static function of(?RewardView $reward): ?self
    {
        return $reward === null ? null : new self($reward->type, $reward->months, $reward->amount === null ? null : Money::of($reward->amount), $reward->freeMonthGrantId, $reward->membershipId, $reward->creditId);
    }
}
