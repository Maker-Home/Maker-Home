<?php

declare(strict_types=1);

namespace App\Http\Resources\Referrals;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Enums\Referrals\ReferralDetail;
use App\Enums\Referrals\ReferralState;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A referral, as the API gives it (REF-1, REF-3, REF-4, SEC-10): one shape for its read and
 * a row of each list. A person who joined with a member's code, the day they joined, and where the referral
 * stands now, worked out at each read. Who joined is named as every person named on a record is, to every
 * person signed in (SEC-10). Why a referral earned nothing, the day it qualifies, when it was settled and the
 * reward it gave are given only to a caller who lists every membership, so a member never dates what befell
 * the person who joined: the referring member is given the status and the name of the person who joined.
 */
#[Example(['id' => 'Bs5kD8tL', 'code' => '7KQ2M9XD', 'joinedOn' => '2030-03-02', 'state' => 'pending', 'detail' => null, 'qualifiesOn' => '2030-06-02', 'settledAt' => null])]
final readonly class Referral
{
    /**
     * @param  PublicId  $id  The referral's id.
     * @param  ?Reference  $referrer  The member whose code was used; null to a caller not signed in.
     * @param  ?Reference  $referred  The person who joined with the code; null to a caller not signed in.
     * @param  string  $code  The code as it was used.
     * @param  string  $joinedOn  The day they joined, in the organization's time zone: the day of the referral.
     * @param  ReferralState  $state  Where it stands now: pending until the new member has stayed long enough and the daily job has settled it, then rewarded, or noReward where their membership lapsed, ended or was refunded first, its first yearly term charged nothing, or it was settled without a reward.
     * @param  ?ReferralDetail  $detail  Why it earned no reward; null while it is pending, and for one rewarded.
     * @param  ?string  $qualifiesOn  The day it qualifies, in the organization's time zone, while it is pending and the day is known; null otherwise.
     * @param  ?\DateTimeInterface  $settledAt  When it was settled; null until it is.
     * @param  ?ReferralReward  $reward  The reward it gave the referring member; null where it gave none.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public ?Reference $referrer,
        #[References('person')] public ?Reference $referred,
        public string $code,
        #[Format(StringFormat::Date)] public string $joinedOn,
        #[Derived] public ReferralState $state,
        #[ShownWith(Permission::MembersReferralView, countsAsUse: false)] #[Derived] public ?ReferralDetail $detail,
        #[ShownWith(Permission::MembersReferralView, countsAsUse: false)] #[Format(StringFormat::Date)] #[Derived] public ?string $qualifiesOn,
        #[ShownWith(Permission::MembersReferralView, countsAsUse: false)] public ?\DateTimeInterface $settledAt,
        #[ShownWith(Permission::MembersReferralView, countsAsUse: false)] #[Derived] public ?ReferralReward $reward,
    ) {}
}
