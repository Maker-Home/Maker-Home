<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Referrals;

use App\Http\Resources\Referrals\Referral as ReferralResource;
use App\Models\Referrals\Referral;
use App\Services\Referrals\ReferralResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a referral (docs/design.md REF-4): the admin's page of one, from the list of referrals or from a
 * person's record, which names the referral they joined by. It answers who referred whom, the day the new
 * member joined, where it stands now, why it earned nothing and the reward it gave, as a row of the list does.
 */
final readonly class ReadReferral
{
    /**
     * @param  ReferralResources  $resources  The answer.
     */
    public function __construct(private ReferralResources $resources) {}

    /**
     * The referral.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Referral  $referralId  The referral the path names.
     */
    public function __invoke(Request $request, Referral $referralId): ReferralResource
    {
        return $this->resources->one($referralId, Caller::of($request));
    }
}
