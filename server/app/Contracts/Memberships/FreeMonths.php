<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Support\ActedBy;
use App\Support\Refusal;

/**
 * The free months of memberships (docs/design.md PAY-73, REF-4), as another part gives and reads them: the
 * one door through which the system gives a membership free months for a record of its own, such as a
 * referral, and how many each membership has left. A free month is not money: it is never refunded, never
 * paid out and never becomes credit.
 */
interface FreeMonths
{
    /**
     * Give a membership free months, once for a record elsewhere: a repeat that names the same record answers
     * the first grant and gives nothing more.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $months  How many, 1 to 12.
     * @param  string  $reason  Why, written for the member, whose invoice shows it; up to 500 characters.
     * @param  ActedBy  $grantedBy  Who or what gives them: an admin, an integration key, or the system.
     * @param  ?string  $sourceRecord  The record they are given for, which names them once; null for an admin's act, which a repeat gives again.
     * @return FreeMonthGrant|Refusal The grant. A refusal with code `notRenewing` for a sponsored or canceled
     *                                membership, `membershipEnded` for one lapsed or ended, or `ownRecord` for one
     *                                that covers the person answerable for the act.
     *
     * @throws \LogicException For a count of months or a reason outside its bounds.
     */
    public function grant(Membership $membership, int $months, string $reason, ActedBy $grantedBy, ?string $sourceRecord): FreeMonthGrant|Refusal;

    /**
     * The free months each of some memberships has left, worked out now.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, int> By the membership's row key.
     */
    public function getMonthsLeftByMembership(array $memberships): array;
}
