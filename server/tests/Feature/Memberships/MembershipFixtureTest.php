<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipStatus;
use App\Models\People\Person;

/**
 * The memberships fixture builds each shape it names, through the services, with the standing it says.
 */
final class MembershipFixtureTest extends MembershipsTestCase
{
    public function test_each_sample_has_the_standing_its_name_says(): void
    {
        $statuses = $this->app->make(MembershipStatuses::class);
        $now = new \DateTimeImmutable;
        $plan = $this->fixture->plan();

        $this->assertSame(MembershipStatus::Good, $statuses->getMembershipStatusAt($this->fixture->inGoodStanding($plan), $now));
        $this->assertSame(MembershipStatus::Grace, $statuses->getMembershipStatusAt($this->fixture->inGrace($plan), $now));
        $this->assertSame(MembershipStatus::Lapsed, $statuses->getMembershipStatusAt($this->fixture->lapsed($plan), $now));
        $this->assertSame(MembershipStatus::Good, $statuses->getMembershipStatusAt($this->fixture->assigned($this->people->person()), $now));
        $family = $this->fixture->family();
        $this->assertNotNull($family['membership']->household_id);
        foreach (['payer', 'adult', 'minor'] as $who) {
            $person = $family[$who];
            $this->assertInstanceOf(Person::class, $person);
            $this->assertSame(MembershipStatus::Good, $statuses->getStatusNow($person)->status, $who);
        }
        $this->assertCount(5, $this->fixture->samples());
    }
}
