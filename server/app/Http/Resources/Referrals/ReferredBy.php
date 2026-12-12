<?php

declare(strict_types=1);

namespace App\Http\Resources\Referrals;

use App\Enums\Referrals\ReferralStatus;
use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\PublicId;
use App\Support\Referrals\PersonReferralDetails;

/**
 * The referral a person joined by, as the API gives it on their record (docs/design.md REF-1, REF-4): the
 * referral, the member who referred them and where it stands now, worked out at each read.
 */
final readonly class ReferredBy
{
    /**
     * @param  PublicId  $referralId  The referral, which readReferral reads whole.
     * @param  ?Reference  $referrer  The member who referred them; null where they are no longer on file.
     * @param  ReferralStatus  $status  Where the referral stands now.
     */
    public function __construct(
        public PublicId $referralId,
        #[References('person')] public ?Reference $referrer,
        public ReferralStatus $status,
    ) {}

    /**
     * The referral a person joined by; null where they joined by none.
     *
     * @param  ?PersonReferralDetails  $facts  What their record says of their referrals; null where it was not read.
     */
    public static function of(?PersonReferralDetails $facts): ?self
    {
        if ($facts === null || $facts->referredById === null || $facts->referredStatus === null) {
            return null;
        }

        return new self($facts->referredById, $facts->referrer === null ? null : Reference::of($facts->referrer), $facts->referredStatus);
    }
}
