<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Memberships\Standing;
use App\Models\People\Person;

/**
 * The memberships fixture builds each shape it names, through the services, with the standing it says.
 */
final class MembershipFixtureTest extends MembershipsTestCase
{
    public function test_each_sample_has_the_standing_its_name_says(): void
    {
        $standings = $this->app->make(MembershipStandings::class);
        $now = new \DateTimeImmutable;
        $plan = $this->fixture->plan();

        $this->assertSame(Standing::Good, $standings->membershipAt($this->fixture->inGoodStanding($plan), $now));
        $this->assertSame(Standing::Grace, $standings->membershipAt($this->fixture->inGrace($plan), $now));
        $this->assertSame(Standing::Lapsed, $standings->membershipAt($this->fixture->lapsed($plan), $now));
        $this->assertSame(Standing::Paused, $standings->membershipAt($this->fixture->paused($plan), $now));
        $this->assertSame(Standing::Good, $standings->membershipAt($this->fixture->assigned($this->people->person()), $now));
        $family = $this->fixture->family();
        $this->assertNotNull($family['membership']->household_id);
        foreach (['payer', 'adult', 'minor'] as $who) {
            $person = $family[$who];
            $this->assertInstanceOf(Person::class, $person);
            $this->assertSame(Standing::Good, $standings->personNow($person)->standing, $who);
        }
        $this->assertCount(6, $this->fixture->samples());
    }
}
