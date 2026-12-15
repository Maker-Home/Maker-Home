<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Access\AccessHours;
use App\Contracts\Access\AccessPlans;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\SessionRequests\Weekday;
use App\Models\Areas\Area;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Areas\AreaHours;
use App\Services\Memberships\PlanService;
use App\Support\Access\AreaHoursInForce;
use App\Support\Access\PlanGrant;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\PlanChange;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Tests\Feature\Certifications\CertificationsTestCase;

/**
 * What the decider reads of plans and of areas' hours (docs/design.md MEM-3, ACC-16, ACC-2 step 4): each
 * membership in good standing or grace that covers a person, as holder or in a household, with its
 * standing, its plan, the areas the plan grants, retired ones among them, the areas above those that are
 * not retired, and its hours, and nothing for one lapsed or pending; and the hours of each area of a
 * place's chain that has them, nearest first, the chain read where it is not given.
 */
final class PlanGrantsAndAreaHoursReadTest extends CertificationsTestCase
{
    /** @var array{person: Person, headers: array<string, string>} */
    private array $keeper;

    private MembershipFixture $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->keeper = $this->keeper();
        $this->memberships = $this->app->make(MembershipFixture::class);
    }

    public function test_each_membership_in_good_standing_or_grace_is_read_with_its_plans_areas_the_areas_above_and_its_hours(): void
    {
        $building = $this->area($this->keeper['headers']);
        $wood = $this->area($this->keeper['headers'], $building);
        $annex = $this->area($this->keeper['headers'], $building);
        $hours = WeeklyHours::of([new WeeklyPeriod(Weekday::Monday, 9 * 60, 17 * 60)]);
        $limited = $this->memberships->plan();
        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($limited, new PlanChange(areaIds: [$wood, $annex], hours: $hours)));
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$annex, headers: $this->keeper['headers'])->assertStatus(200);
        $every = $this->memberships->plan();
        $person = $this->app->make(PersonFixture::class)->person();
        $this->membership($person, $limited, -3);
        $this->membership($person, $every, 20);
        $this->membership($person, $this->memberships->plan(), -40);

        $grants = $this->grantsAt($person, CarbonImmutable::now()->toDateTimeImmutable());

        $this->assertSame([
            [MembershipStatus::Grace, $limited->id, [$this->keyOf($wood), $this->keyOf($annex)], [$this->keyOf($building)], [[Weekday::Monday, 540, 1020]]],
            [MembershipStatus::Good, $every->id, [], [], []],
        ], array_map(self::shape(...), $grants), 'The lapsed one is left out; the retired annex is still granted, and nothing is above it.');
    }

    public function test_a_households_member_is_read_with_the_households_plan_and_nobody_uncovered_with_any(): void
    {
        $family = $this->memberships->family();
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertSame([[MembershipStatus::Good, $family['membership']->plan_id, [], [], []]], array_map(self::shape(...), $this->grantsAt($family['minor'], $now)));
        $this->assertSame([], $this->grantsAt($this->app->make(PersonFixture::class)->person(), $now));
        $this->assertSame([], $this->grantsAt($family['adult'], $now->modify('-60 days')), 'Before the membership was paid for.');
    }

    public function test_the_hours_of_each_area_of_a_chain_that_has_them_are_read_nearest_first_the_chain_read_where_not_given(): void
    {
        [$top, $middle, $bottom] = $this->chain($this->keeper['headers'], 3);
        $tool = $this->tool($this->keeper['headers'], $bottom);
        $loose = $this->tool($this->keeper['headers']);
        $morning = WeeklyHours::of([new WeeklyPeriod(Weekday::Monday, 6 * 60, 12 * 60)]);
        $day = WeeklyHours::of([new WeeklyPeriod(Weekday::Tuesday, 9 * 60, 17 * 60)]);
        $this->app->make(AreaHours::class)->set($this->areaOf($top), $day);
        $this->app->make(AreaHours::class)->set($this->areaOf($bottom), $morning);
        $hours = $this->app->make(AccessHours::class);
        $area = $this->areaOf($bottom);
        $shape = static fn (AreaHoursInForce $inForce): array => [$inForce->area->public_id, $inForce->hours->all()];

        $this->assertEquals([[$bottom, $morning->all()], [$top, $day->all()]], array_map($shape, $hours->listHours($area, $area->chain())));
        $this->assertEquals([[$bottom, $morning->all()], [$top, $day->all()]], array_map($shape, $hours->listHours($this->toolOf($tool))), 'A tool\'s chain, read.');
        $this->assertSame([], $hours->listHours($this->toolOf($loose)));
        $this->assertEquals([[$top, $day->all()]], array_map($shape, $hours->listHours($this->areaOf($middle))), 'The middle has none of its own, and the top\'s hold.');
    }

    /**
     * What a person's plans grant at a moment, from where they stand then, as the decider asks it.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<PlanGrant>
     */
    private function grantsAt(Person $person, \DateTimeImmutable $at): array
    {
        return $this->app->make(AccessPlans::class)->listGrants($this->app->make(MembershipStatuses::class)->getStatusAt($person, $at), $at);
    }

    /**
     * Open a membership of a person on a plan, paid for thirty days to a day.
     *
     * @param  Person  $person  The holder.
     * @param  Plan  $plan  The plan.
     * @param  int  $through  The last paid day, in days from today.
     */
    private function membership(Person $person, Plan $plan, int $through): void
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($person, $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $memberships->recordPeriod($membership, $this->memberships->day($through - 30), $this->memberships->day($through), MembershipWriter::Payment);
    }

    /**
     * A grant as plain values: its standing, its plan's row key, the areas, the areas above and the hours.
     *
     * @param  PlanGrant  $grant  The grant.
     * @return array{0: MembershipStatus, 1: int, 2: list<int>, 3: list<int>, 4: list<array{0: Weekday, 1: int, 2: int}>}
     */
    private static function shape(PlanGrant $grant): array
    {
        $keys = $grant->areaKeys;
        sort($keys);

        return [$grant->status, $grant->plan->id, $keys, $grant->aboveKeys, array_map(static fn (WeeklyPeriod $period): array => [$period->dayOfWeek, $period->opensMinute, $period->closesMinute], $grant->hours->all())];
    }

    /**
     * An area's row key by its id.
     *
     * @param  string  $id  The id.
     */
    private function keyOf(string $id): int
    {
        return $this->areaOf($id)->id;
    }

    /**
     * An area by its id.
     *
     * @param  string  $id  The id.
     */
    private function areaOf(string $id): Area
    {
        return (new Area)->newQuery()->where('public_id', $id)->firstOrFail();
    }

    /**
     * A tool by its id.
     *
     * @param  string  $id  The id.
     */
    private function toolOf(string $id): Tool
    {
        return (new Tool)->newQuery()->where('public_id', $id)->firstOrFail();
    }
}
