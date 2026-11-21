<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\Households;
use App\Models\Memberships\Membership;

/**
 * Whether a membership covers a person today (docs/design.md PAY-26, PAY-73): its holder, the person it is
 * answered as, or a person with a place in the household it covers. An admin's act that would favor the
 * person answerable for it, an extension of grace or a giving of free months, is refused on one that does.
 */
final readonly class MembershipCoverage
{
    /**
     * @param  Households  $households  The households a person is in today.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private Households $households,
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

        return $membership->household_id !== null && in_array($membership->household_id, $this->households->householdKeysOn([$personKey], $this->days->today())[$personKey] ?? [], true);
    }
}
