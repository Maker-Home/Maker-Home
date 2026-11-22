<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ReferralDetail;
use App\ApiClient\ReferralReward;
use App\ApiClient\ReferralRewardType;
use App\ApiClient\ReferralStatus;

/**
 * A referral in the words its pages show (docs/design.md REF-1 to REF-4): where it stands, as a short label
 * with the kit's colour for it, why it earned no reward, and the reward it gave. Every status, detail and
 * figure is the API's; these only say it. A value a newer server sends that this frontend's client does not
 * know reads as its own words ({@see Words}).
 */
final class ReferralWords
{
    /**
     * Where a referral stands, as its short label.
     *
     * @param  ReferralStatus|string  $status  The status the API derives, or the text of one this client does not know.
     */
    public static function status(ReferralStatus|string $status): string
    {
        return match ($status) {
            ReferralStatus::Pending => 'Pending',
            ReferralStatus::Rewarded => 'Rewarded',
            ReferralStatus::NoReward => 'No reward',
            default => Words::of($status),
        };
    }

    /**
     * The kit's colour for a status's badge: amber while it waits, green once rewarded, grey where it earned nothing.
     *
     * @param  ReferralStatus|string  $status  The status the API derives.
     * @return string The badge's class.
     */
    public static function statusBadge(ReferralStatus|string $status): string
    {
        return match ($status) {
            ReferralStatus::Pending => 'badge bg-warning-lt',
            ReferralStatus::Rewarded => 'badge bg-success-lt',
            default => 'badge bg-secondary-lt',
        };
    }

    /**
     * Why a referral earned no reward, for an admin.
     *
     * @param  ReferralDetail|string|null  $detail  The detail the API gives; null where it gives none.
     * @return string The words, or a dash for none.
     */
    public static function detail(ReferralDetail|string|null $detail): string
    {
        return match ($detail) {
            null => '—',
            ReferralDetail::Lapsed => 'Lapsed',
            ReferralDetail::Ended => 'Ended',
            ReferralDetail::Refunded => 'Refunded',
            ReferralDetail::NotCharged => 'Nothing charged',
            ReferralDetail::SamePlan => 'Same household or plan',
            ReferralDetail::ReferrerNotRenewing => 'Referrer not renewing',
            ReferralDetail::ReferrerNotMember => 'Referrer not a member',
            default => Words::of($detail),
        };
    }

    /**
     * The reward a referral gave: `2 free months`, or the credit's amount as money reads.
     *
     * @param  ReferralReward  $reward  The reward, as the API gives it.
     */
    public static function reward(ReferralReward $reward): string
    {
        if ($reward->type === ReferralRewardType::FreeMonths && $reward->months !== null) {
            return $reward->months === 1 ? '1 free month' : $reward->months.' free months';
        }
        if ($reward->type === ReferralRewardType::Credit && $reward->amount !== null) {
            return MembershipWords::money($reward->amount).' credit';
        }

        return Words::of($reward->type);
    }
}
