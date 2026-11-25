<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;

/**
 * What pricing the terms of some memberships reads, read for them all at once by
 * the memberships' source of things to bill: the plan each term is billed at and each account's billing day. It is made
 * for one call and dropped when that call answers, so what it holds is read at the moment the call
 * decides by it, as a read of one membership would be. Nothing in it is stored or kept across calls.
 */
final readonly class MembershipTermReads
{
    /**
     * @param  \Closure(Membership, string): Plan  $plans  The plan a term of one of the memberships beginning on a day is billed at.
     * @param  array<int, ?BillingDay>  $billingDays  The billing day of each membership's account, by its row key; null where none was begun.
     */
    public function __construct(
        private \Closure $plans,
        private array $billingDays,
    ) {}

    /**
     * The plan a term of one of the memberships beginning on a day is billed at.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The term's first day, `Y-m-d`.
     */
    public function planFor(Membership $membership, string $termStartsOn): Plan
    {
        return ($this->plans)($membership, $termStartsOn);
    }

    /**
     * The billing day of one of the memberships' account; null where none was begun.
     *
     * @param  Membership  $membership  The membership.
     *
     * @throws \LogicException When the membership was not among those read.
     */
    public function billingDayOf(Membership $membership): ?BillingDay
    {
        if (! array_key_exists($membership->id, $this->billingDays)) {
            throw new \LogicException('The billing day of a membership is read before its terms are priced.');
        }

        return $this->billingDays[$membership->id];
    }
}
