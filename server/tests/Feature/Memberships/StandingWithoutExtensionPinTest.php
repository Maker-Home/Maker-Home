<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;

/**
 * What standing answers for a membership whose grace no admin extended: the plan's grace alone makes every day, and
 * reading the facts of a page costs the same few statements whatever its length (MEM-6, PAY-26).
 */
final class StandingWithoutExtensionPinTest extends MembershipsTestCase
{
    public function test_a_membership_with_no_extension_reads_as_its_plans_grace_makes_it_on_every_day(): void
    {
        $this->freezeTime();
        $membership = $this->paid(0, 30, 14);
        $statuses = $this->app->make(MembershipStatuses::class);
        $read = [];
        foreach (range(-2, 50) as $offset) {
            $read[$offset] = $statuses->getDetailsByMembership([$membership])[$membership->id]->getStatusOn($this->fixture->day($offset), false);
        }
        $details = $statuses->getDetailsByMembership([$membership])[$membership->id];

        foreach ($read as $offset => $status) {
            $expected = match (true) {
                $offset < 0 => MembershipStatus::Pending,
                $offset <= 30 => MembershipStatus::Good,
                $offset <= 44 => MembershipStatus::Grace,
                default => MembershipStatus::Lapsed,
            };
            $this->assertSame($expected, $status, "Day {$offset}.");
        }
        $this->assertSame([$this->fixture->day(0), $this->fixture->day(31), $this->fixture->day(45)], $details->boundaryDays());
    }

    /**
     * A membership of a new person on a new plan, with one paid span counted in days from today.
     *
     * @param  int  $from  The first day.
     * @param  int  $through  The last paid day.
     * @param  int  $graceDays  The plan's grace period in days.
     */
    private function paid(int $from, int $through, int $graceDays): Membership
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($this->people->person(), $this->fixture->plan(1, $graceDays)));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }
}
