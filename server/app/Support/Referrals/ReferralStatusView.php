<?php

declare(strict_types=1);

namespace App\Support\Referrals;

use App\Enums\Referrals\ReferralDetail;
use App\Enums\Referrals\ReferralStatus;
use App\Services\Referrals\ReferralStatusService;

/**
 * Where one referral stands now, as {@see ReferralStatusService} works it out at each read (docs/design.md
 * REF-3, REF-4, P6): its status, why it earned nothing where it did not, the day it qualifies, the
 * reward it gave, and whether it has qualified and waits to be settled.
 */
final readonly class ReferralStatusView
{
    /**
     * @param  ReferralStatus  $status  Where it stands.
     * @param  ?ReferralDetail  $detail  Why it earned nothing; null otherwise.
     * @param  ?string  $qualifiesOn  The day it qualifies while it is pending, `Y-m-d`; null where it is not pending or the day is not known yet.
     * @param  ?ReferralReward  $reward  The reward it gave; null where it gave none.
     * @param  bool  $qualified  Whether it qualified and is not settled yet, so the daily job settles it.
     */
    public function __construct(
        public ReferralStatus $status,
        public ?ReferralDetail $detail = null,
        public ?string $qualifiesOn = null,
        public ?ReferralReward $reward = null,
        public bool $qualified = false,
    ) {}
}
