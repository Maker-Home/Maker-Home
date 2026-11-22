<?php

declare(strict_types=1);

namespace App\Support\Referrals;

use App\Enums\Referrals\ReferralRewardType;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * The reward a referral gave the referring member (docs/design.md REF-2, REF-4): free months, by the grant
 * that gave them and its membership, or credit, by the credit given. Worked out from the records the reward made, never stored
 * on the referral.
 */
final readonly class ReferralReward
{
    /**
     * @param  ReferralRewardType  $type  Which reward it was.
     * @param  ?int  $months  How many free months; null for credit.
     * @param  ?Money  $amount  How much credit; null for free months.
     * @param  ?PublicId  $freeMonthGrantId  The grant that gave the free months; null for credit.
     * @param  ?PublicId  $membershipId  The membership the grant was given to; null for credit.
     * @param  ?PublicId  $creditId  The credit given; null for free months.
     */
    public function __construct(
        public ReferralRewardType $type,
        public ?int $months,
        public ?Money $amount,
        public ?PublicId $freeMonthGrantId,
        public ?PublicId $membershipId,
        public ?PublicId $creditId,
    ) {}
}
