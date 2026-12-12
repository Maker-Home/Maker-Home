<?php

declare(strict_types=1);

namespace Tests\Feature\Seams;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\TermPlans;
use Database\Fixtures\MembershipFixture;
use Tests\Support\FakeActorContext;
use Tests\Support\Seams\FakeTermPlans;
use Tests\TestCase;

/**
 * The plan of a term until the membership changes part binds its own (docs/design.md MEM-7): every term,
 * whatever day it begins, is billed at the plan on record; the fake a test sets answers a waiting change
 * from its day on and the default before it.
 */
final class TermPlansDefaultTest extends TestCase
{
    public function test_every_term_is_billed_at_the_plan_on_record_until_a_change_can_wait(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $fixture = $this->app->make(MembershipFixture::class);
        $plan = $fixture->plan();
        $other = $fixture->plan();
        $membership = $fixture->inGoodStanding($plan);
        $default = $this->app->make(TermPlans::class);

        $this->assertSame($plan->public_id, $default->getPlan($membership, $fixture->day(0))->public_id);
        $this->assertSame($plan->public_id, $default->getPlan($membership, $fixture->day(400))->public_id);

        $fake = new FakeTermPlans($default);
        $fake->changeFrom($membership, $fixture->day(30), $other);
        $this->assertSame($plan->public_id, $fake->getPlan($membership, $fixture->day(29))->public_id);
        $this->assertSame($other->public_id, $fake->getPlan($membership, $fixture->day(30))->public_id);
    }
}
