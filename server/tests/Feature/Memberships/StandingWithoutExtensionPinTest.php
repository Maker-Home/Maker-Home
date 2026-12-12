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
use Illuminate\Support\Facades\DB;

/**
 * What standing answers for a membership whose grace no admin extended (docs/design.md MEM-6, PAY-26):
 * every day from before it began to past its lapse reads as the plan's grace alone makes it, the days on
 * which it may change are the spans' and the grace's alone, and reading the facts of a page costs the same
 * few statements whatever its length, the extensions read with the spans. Held so that an extension
 * changes nothing of a membership without one.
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

    public function test_the_facts_of_a_page_cost_the_same_statements_for_one_membership_as_for_four(): void
    {
        $this->freezeTime();
        $one = [$this->paid(0, 30, 14)];
        $four = [$this->paid(0, 30, 14), $this->paid(-40, -10, 14), $this->paid(-60, -50, 0), $this->paid(5, 35, 7)];
        $statuses = $this->app->make(MembershipStatuses::class);
        $statuses->getDetailsByMembership($one);

        $this->assertSame($this->statementsOf(static fn (): array => $statuses->getDetailsByMembership($one)), $this->statementsOf(static fn (): array => $statuses->getDetailsByMembership($four)));
    }

    /**
     * How many statements a read runs.
     *
     * @param  \Closure(): mixed  $read  The read.
     */
    private function statementsOf(\Closure $read): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $read();

        return $count - $before;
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
