<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\NewMembership;
use Carbon\CarbonImmutable;

/**
 * A term that its membership's end falls inside is billed up to that end, by the day (docs/design.md
 * PAY-6, PAY-33, MEM-9): the line runs from the term's first day to the membership's last, and its amount
 * is that many of the term's days at the plan's price, rounded down.
 */
final class EndingTermTest extends BillingTestCase
{
    public function test_a_term_its_membership_ends_inside_is_billed_up_to_the_end(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $due = $billingDay->monthsAfter($today, 1);
        $endsOn = MembershipTermDays::after($due, 9);
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $this->planOf(), endsOn: $endsOn));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->firstTerm($payer, $membership, $today, MembershipTermDays::lastOf($billingDay, $today), 2500);

        $this->onDay($due);
        $this->runHour();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals);
        $line = $this->linesOf($renewals[0])[0];
        $termDays = (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse(MembershipTermDays::lastOf($billingDay, $due))) + 1;
        $this->assertSame([$due, $endsOn, intdiv(2500 * 10, $termDays)], [$line->term_starts_on, $line->term_ends_on, $line->amount]);
        $this->assertSame(intdiv(2500 * 10, $termDays), $this->stored(Charge::class)->where('person_id', $payer->id)->sole()->amount);
    }
}
