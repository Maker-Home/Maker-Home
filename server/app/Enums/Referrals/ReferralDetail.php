<?php

declare(strict_types=1);

namespace App\Enums\Referrals;

/**
 * Why a referral earned no reward (docs/design.md REF-3, REF-4), for an admin: worked out at each read, or
 * the settlement written when the referral was settled.
 */
enum ReferralDetail: string
{
    /** The new member's membership lapsed before it qualified. */
    case Lapsed = 'lapsed';

    /** The new member's membership ended before it qualified. */
    case Ended = 'ended';

    /** A payment of the new member's membership was refunded before it qualified. */
    case Refunded = 'refunded';

    /** The new member's first yearly term charged nothing, so no payment of it can qualify the referral. */
    case NotCharged = 'notCharged';

    /** When it qualified, the two people shared a plan or a household. */
    case SamePlan = 'samePlan';

    /** When it qualified, the referring member's membership did not renew, so it could not be given free months. */
    case ReferrerNotRenewing = 'referrerNotRenewing';

    /** When it qualified, the referring member was not in good standing or grace. */
    case ReferrerNotMember = 'referrerNotMember';
}
