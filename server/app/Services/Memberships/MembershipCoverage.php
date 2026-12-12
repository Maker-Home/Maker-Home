<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\HouseholdRepository;
use App\Models\Memberships\Membership;
use App\Models\People\Household;

/**
 * Whether a membership covers a person today (docs/design.md PAY-26, PAY-73): its holder, the person it is
 * answered as, or a person with a place in the household it covers. An admin's act that would favor the
 * person answerable for it, an extension of grace or a giving of free months, is refused on one that does.
 * Who gains from a membership's dues not being charged is wider: also whoever pays for it, its own payer or
 * the payer of its household, so a giving of free months is refused to them as well.
 */
final readonly class MembershipCoverage
{
    /**
     * @param  HouseholdRepository  $households  The households a person is in today.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private HouseholdRepository $households,
        private MembershipDays $days,
    ) {}

    /**
     * Whether the membership covers the person today.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $personKey  The person's row key.
     */
    public function covers(Membership $membership, int $personKey): bool
    {
        if ($membership->person_id === $personKey || $membership->personKey() === $personKey) {
            return true;
        }

        return $membership->household_id !== null && in_array($membership->household_id, $this->households->getHouseholdKeysOnDate([$personKey], $this->days->today())[$personKey] ?? [], true);
    }

    /**
     * Whether the person gains when the membership's dues are not charged: it covers them today, or they pay
     * for it, as its own payer or as the payer of the household it covers.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $personKey  The person's row key.
     */
    public function gainsFrom(Membership $membership, int $personKey): bool
    {
        if ($this->covers($membership, $personKey) || $membership->payer_person_id === $personKey) {
            return true;
        }

        return $membership->household_id !== null && Household::query()->whereKey($membership->household_id)->where('payer_person_id', $personKey)->exists();
    }
}
