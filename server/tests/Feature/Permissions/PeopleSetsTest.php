<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PeopleSets\PeopleSet;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\PeopleSets\MembersInGoodStanding;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use PHPUnit\Framework\Attributes\Group;

/**
 * The one registry of sets of people and the four sets of this phase (docs/design.md MSG-3, CNT-1,
 * SLK-4, P6): members in good standing, members in good standing or grace, members on a plan and the
 * holders of a role, each asked whether a person is in it at a moment, now or past, and for its people now.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class PeopleSetsTest extends PermissionsTestCase
{
    private MembershipFixture $memberships;

    private PeopleSets $sets;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = $this->app->make(MembershipFixture::class);
        $this->sets = $this->app->make(PeopleSets::class);
    }

    public function test_the_four_sets_are_registered(): void
    {
        $this->assertSame(PeopleSetKey::cases(), $this->sets->keys());
    }

    #[Group('slow')]
    public function test_good_standing_and_good_standing_or_grace_hold_who_their_standing_says_now_and_at_a_moment_past(): void
    {
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        $grace = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGrace()));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));
        $nobody = $this->person();
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $goodStanding = new PeopleSetChoice(PeopleSetKey::GoodStanding);
        $members = new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace);

        $this->assertSame([true, false, false, false], array_map(fn (Person $person): bool => $this->sets->contains($goodStanding, $person, $now), [$good, $grace, $lapsed, $nobody]));
        $this->assertSame([true, true, false, false], array_map(fn (Person $person): bool => $this->sets->contains($members, $person, $now), [$good, $grace, $lapsed, $nobody]));
        $this->assertTrue($this->sets->contains($goodStanding, $lapsed, $now->modify('-40 days')), 'The lapsed member was in good standing forty days ago.');

        $inGood = array_map(static fn (Person $person): int => $person->id, $this->sets->people($goodStanding));
        $inMembers = array_map(static fn (Person $person): int => $person->id, $this->sets->people($members));
        $this->assertContains($good->id, $inGood);
        $this->assertNotContains($grace->id, $inGood);
        $this->assertContains($grace->id, $inMembers);
        $this->assertNotContains($lapsed->id, $inMembers);
        $this->assertNotContains($nobody->id, $inMembers);
    }

    public function test_members_on_a_plan_are_those_its_memberships_make_members_holder_and_household_alike(): void
    {
        $plan = $this->asSomeone(fn (): Plan => $this->memberships->plan());
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding($plan)));
        $grace = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGrace($plan)));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed($plan)));
        $elsewhere = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        ['membership' => $family, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->memberships->family());
        $familyPlan = $family->plan_id;
        $onPlan = new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id);
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertSame([true, true, false, false], array_map(fn (Person $person): bool => $this->sets->contains($onPlan, $person, $now), [$good, $grace, $lapsed, $elsewhere]));
        $this->assertSame([$good->id, $grace->id], array_map(static fn (Person $person): int => $person->id, $this->sets->people($onPlan)));
        $familyChoice = new PeopleSetChoice(PeopleSetKey::OnPlan, $this->stored(Plan::class)->findOrFail($familyPlan)->public_id);
        $covered = array_map(static fn (Person $person): int => $person->id, $this->sets->people($familyChoice));
        sort($covered);
        $expected = [$payer->id, $adult->id, $minor->id];
        sort($expected);
        $this->assertSame($expected, $covered, 'Everyone the family membership covers is on its plan.');
        $this->assertFalse($this->sets->contains(new PeopleSetChoice(PeopleSetKey::OnPlan, $this->ids->next()->value), $good, $now), 'A plan not on record holds nobody.');
        $this->assertSame([], $this->sets->people(new PeopleSetChoice(PeopleSetKey::OnPlan, $this->ids->next()->value)));
    }

    public function test_the_holders_of_a_role_are_those_whose_holding_counts_at_the_moment(): void
    {
        $role = $this->role();
        $holder = $this->person();
        $this->grantRoleTo($holder, $role);
        $ended = $this->person();
        $this->grantRoleTo($ended, $role, CarbonImmutable::now()->addHour());
        $other = $this->person();
        $this->grantRoleTo($other, $this->role());
        $choice = new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id);
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertSame([true, true, false], array_map(fn (Person $person): bool => $this->sets->contains($choice, $person, $now), [$holder, $ended, $other]));
        $this->assertSame([$holder->id, $ended->id], array_map(static fn (Person $person): int => $person->id, $this->sets->people($choice)));

        $this->travelTo(CarbonImmutable::now()->addHours(2));
        $this->assertFalse($this->sets->contains($choice, $ended, CarbonImmutable::now()->toDateTimeImmutable()), 'A holding past its end holds no more.');
        $this->assertTrue($this->sets->contains($choice, $ended, $now), 'It still held at the moment before its end.');
        $this->assertFalse($this->sets->contains($choice, $holder, $now->modify('-1 day')), 'Nor before it was given.');
        $this->assertSame([$holder->id], array_map(static fn (Person $person): int => $person->id, $this->sets->people($choice)));
    }

    public function test_a_set_nobody_registered_holds_nobody_and_each_set_is_registered_once(): void
    {
        $sets = new PeopleSets;
        $person = $this->person();

        $this->assertFalse($sets->contains(new PeopleSetChoice(PeopleSetKey::GoodStanding), $person, CarbonImmutable::now()->toDateTimeImmutable()));
        $this->assertSame([], $sets->people(new PeopleSetChoice(PeopleSetKey::GoodStanding)));
        $sets->add(PeopleSetKey::GoodStanding, fn (): PeopleSet => $this->app->make(MembersInGoodStanding::class));
        $this->expectException(\LogicException::class);
        $sets->add(PeopleSetKey::GoodStanding, fn (): PeopleSet => $this->app->make(MembersInGoodStanding::class));
    }

    public function test_each_set_says_whether_it_can_be_chosen_with_the_record_it_names(): void
    {
        $plan = $this->asSomeone(fn (): Plan => $this->memberships->plan());
        $role = $this->role();
        $retired = $this->role();
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(RoleService::class)->retire($retired, ActedBy::system())));

        $this->assertTrue($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::GoodStanding)));
        $this->assertTrue($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace)));
        $this->assertTrue($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::OnPlan, $this->ids->next()->value)), 'A plan not on record.');
        $this->assertTrue($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)));
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::RoleHolders, $retired->public_id)), 'A role since retired.');
        $this->assertFalse($this->sets->choosable(new PeopleSetChoice(PeopleSetKey::RoleHolders, $plan->public_id)), 'A plan is no role.');
        $this->assertFalse($this->app->make(MembersInGoodStanding::class)->isChoosable($plan->public_id), 'A set that names no record takes none.');
        $this->assertFalse((new PeopleSets)->choosable(new PeopleSetChoice(PeopleSetKey::GoodStanding)), 'A set nobody registered.');
    }

    public function test_a_set_is_chosen_with_a_record_exactly_when_it_names_one(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PeopleSetChoice(PeopleSetKey::OnPlan);
    }

    /**
     * Who holds a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holder(Membership $membership): Person
    {
        return $this->stored(Person::class)->findOrFail($membership->person_id);
    }
}
