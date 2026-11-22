<?php

declare(strict_types=1);

namespace App\Http\Resources\Referrals;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Enums\Referrals\ReferralDetail;
use App\Enums\Referrals\ReferralStatus;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A referral, as the API gives it (docs/design.md REF-1, REF-3, REF-4, SEC-10): one shape for its read and
 * a row of each list. A person who joined with a member's code, the day they joined, and where the referral
 * stands now, worked out at each read. Who joined, why a referral earned nothing, the day it qualifies, when
 * it was settled and the reward it gave are given only to a caller who lists every membership, so a member
 * never learns who joined on their code, nor dates what befell them: the referring member is given the status
 * alone.
 */
final readonly class Referral
{
    /**
     * @param  PublicId  $id  The referral's id.
     * @param  ?PersonSummary  $referrer  The member whose code was used; null where the caller may not see their name.
     * @param  ?PersonSummary  $referred  The person who joined with the code; null where the caller may not see their name.
     * @param  string  $code  The code as it was used.
     * @param  string  $joinedOn  The day they joined, in the organization's time zone: the day of the referral.
     * @param  ReferralStatus  $status  Where it stands now: pending until the new member has stayed long enough and the daily job has settled it, then rewarded, or noReward where their membership lapsed, ended or was refunded first, its first yearly term charged nothing, or it was settled without a reward.
     * @param  ?ReferralDetail  $detail  Why it earned no reward; null while it is pending or where it was rewarded.
     * @param  ?string  $qualifiesOn  The day it qualifies, in the organization's time zone, while it is pending and the day is known; null otherwise.
     * @param  ?\DateTimeInterface  $settledAt  When it was settled; null until it is.
     * @param  ?ReferralReward  $reward  The reward it gave the referring member; null where it gave none.
     */
    public function __construct(
        public PublicId $id,
        public ?PersonSummary $referrer,
        #[ShownWith(Permission::MembersMembershipList, countsAsUse: false)] public ?PersonSummary $referred,
        public string $code,
        #[Format(StringFormat::Date)] public string $joinedOn,
        #[Derived] public ReferralStatus $status,
        #[ShownWith(Permission::MembersMembershipList, countsAsUse: false)] #[Derived] public ?ReferralDetail $detail,
        #[ShownWith(Permission::MembersMembershipList, countsAsUse: false)] #[Format(StringFormat::Date)] #[Derived] public ?string $qualifiesOn,
        #[ShownWith(Permission::MembersMembershipList, countsAsUse: false)] public ?\DateTimeInterface $settledAt,
        #[ShownWith(Permission::MembersMembershipList, countsAsUse: false)] #[Derived] public ?ReferralReward $reward,
    ) {}
}
