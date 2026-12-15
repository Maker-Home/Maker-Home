<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\SessionRequests\Weekday;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\RegistrationState;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use App\Support\Access\AccessWords;
use App\Support\Access\AgeLineInForce;
use App\Support\Access\PlaceCertifications;
use App\Support\Access\RegistrationAccess;
use App\Support\Areas\AreaChain;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;
use App\Support\People\AgeBand;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\TimeSpan;
use Database\Fixtures\Samples\CertificationSamples;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessPlans;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStatuses;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The decider's step 4 for a membership in good standing or grace (docs/design.md ACC-2, ACC-3, ACC-16,
 * MEM-3, EVT-34, EVT-36, D303): a plan that grants an area covers it, the areas inside it, the tools in
 * them and the areas above it, and not an area beside it; a tool in no area only by a plan of every area,
 * and hardware nowhere by every plan; `planNotValidHere` where no plan covers the place, and `outsideHours`
 * outside a plan's hours or those of an area of the place's chain, with when it next opens; good standing
 * before grace, and the payment overdue only from a grace membership that allows; a registration that
 * lets in a member step 4 refused, never held to the hours; a session pass that reads neither; and the order
 * of the reasons. The clock stands still: every moment is built from one fixed moment.
 */
final class PlanAndHoursDecisionTest extends TestCase
{
    private ScriptedStatuses $statuses;

    private ScriptedAccessRegistrations $registrations;

    private ScriptedAccessCertifications $certifications;

    private ScriptedStepsFiveAndSix $steps;

    private AccessDecision $decision;

    /** A Monday at noon on the organization's clock, which is UTC. */
    private \DateTimeImmutable $noon;

    private Area $building;

    private Area $woodShop;

    private Area $finishing;

    private Area $metalShop;

    private Tool $saw;

    private Tool $lathe;

    private Tool $loose;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->statuses = new ScriptedStatuses;
        $this->statuses->standing = MembershipStatus::Good;
        $this->registrations = new ScriptedAccessRegistrations;
        $this->certifications = new ScriptedAccessCertifications;
        $this->steps = new ScriptedStepsFiveAndSix;
        $this->decision = new AccessDecision($this->statuses, $this->registrations, new ScriptedAccessDoors, $this->certifications, ...$this->steps->parts());
        $this->noon = (new \DateTimeImmutable('@2000000000'))->modify('next monday')->setTime(12, 0);
        $this->building = self::area(1, null);
        $this->woodShop = self::area(2, 1);
        $this->finishing = self::area(3, 2);
        $this->metalShop = self::area(4, 1);
        $this->saw = self::tool(11, 2);
        $this->lathe = self::tool(12, 4);
        $this->loose = self::tool(13, null);
    }

    public function test_a_granted_area_covers_itself_what_is_inside_it_and_the_areas_above_it_and_not_one_beside_it_nor_hardware_located_nowhere(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [2], [1])];
        $expected = [
            'the wood shop' => [$this->woodShop, true],
            'an area inside it' => [$this->finishing, true],
            'a tool inside it' => [$this->saw, true],
            'the building, the way in to it' => [$this->building, true],
            'the metal shop beside it' => [$this->metalShop, false],
            'a tool in the metal shop' => [$this->lathe, false],
            'a tool in no area' => [$this->loose, false],
            'hardware located nowhere' => [null, false],
        ];

        foreach ($expected as $where => [$place, $allowed]) {
            $result = $this->ask($place);

            $this->assertSame($allowed ? [] : [AccessReason::PlanNotValidHere], $result->reasons, $where);
        }
    }

    public function test_a_plan_of_every_area_covers_every_place_a_tool_in_no_area_among_them(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant()];

        foreach ([$this->woodShop, $this->finishing, $this->saw, $this->building, $this->metalShop, $this->lathe, $this->loose, null] as $place) {
            $this->assertTrue($this->ask($place)->allowed);
        }
    }

    public function test_a_place_no_plan_covers_is_refused_not_on_your_plan_and_told_to_ask_about_plans(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1])];

        $result = $this->ask($this->saw);

        $this->assertSame([false, [AccessReason::PlanNotValidHere], null], [$result->allowed, $result->reasons, $result->opensAt]);
        $this->assertSame(['Not on your plan', 'Ask about plans'], self::lines($result, $this->noon));
        $this->assertSame([], $this->steps->hours->asked, 'No area\'s hours are read where no plan covers the place.');
    }

    public function test_a_plan_whose_areas_are_all_retired_covers_nothing_hardware_located_nowhere_included(): void
    {
        // A retired area granted is still granted, and nothing is above it: nothing is reached through it.
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [9], [])];

        foreach ([$this->building, $this->woodShop, $this->saw, $this->loose, null] as $place) {
            $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($place)->reasons);
        }
    }

    public function test_hardware_located_nowhere_is_covered_by_a_plan_of_every_area_held_to_its_hours_and_by_no_plan_that_names_areas(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [], [], self::hours([Weekday::Monday, 9 * 60, 17 * 60]))];
        $this->assertTrue($this->ask(null)->allowed);
        $this->assertSame([AccessReason::OutsideHours], $this->ask(null, $this->noon->setTime(18, 0))->reasons);

        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [2], [1])];
        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask(null)->reasons);
    }

    public function test_outside_hours_wins_where_one_membership_covers_the_place_outside_its_hours_and_another_the_hour_but_not_the_place_since_one_must_cover_both(): void
    {
        $this->steps->plans->grants = [
            ScriptedAccessPlans::grant(MembershipStatus::Good, [2], [1], self::hours([Weekday::Tuesday, 9 * 60, 17 * 60])),
            ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1]),
        ];

        $result = $this->ask($this->saw);

        $this->assertEquals([[AccessReason::OutsideHours], $this->noon->modify('+1 day')->setTime(9, 0)], [$result->reasons, $result->opensAt], 'The metal shop\'s plan is open now but does not cover the saw; the wood shop\'s covers it but is closed: no one plan covers both.');
    }

    public function test_outside_the_plans_hours_is_refused_with_when_it_next_opens(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [], [], self::hours([Weekday::Monday, 9 * 60, 17 * 60], [Weekday::Tuesday, 9 * 60, 17 * 60]))];

        $this->assertTrue($this->ask($this->saw, $this->noon->setTime(9, 0))->allowed, 'From the minute it opens.');
        $this->assertTrue($this->ask($this->saw, $this->noon->setTime(16, 59, 59))->allowed);
        $closed = $this->ask($this->saw, $this->noon->setTime(17, 0));
        $early = $this->ask(null, $this->noon->setTime(8, 59, 59));

        $this->assertEquals([[AccessReason::OutsideHours], $this->noon->modify('+1 day')->setTime(9, 0)], [$closed->reasons, $closed->opensAt], 'Up to, but not including, the minute it closes.');
        $this->assertSame(['Outside hours', 'From Tue 9:00 am'], self::lines($closed, $this->noon->setTime(17, 0)));
        $this->assertEquals([[AccessReason::OutsideHours], $this->noon->setTime(9, 0)], [$early->reasons, $early->opensAt], 'Hardware located nowhere asks the plan\'s hours too.');
        $this->assertSame(['Outside hours', 'From 9:00 am'], self::lines($early, $this->noon->setTime(8, 59, 59)));
    }

    public function test_outside_the_hours_of_an_area_above_the_place_is_refused_with_when_it_next_opens(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant()];
        $this->steps->hours->give($this->building, self::hours([Weekday::Monday, 8 * 60, 22 * 60], [Weekday::Tuesday, 8 * 60, 22 * 60]));
        $this->steps->hours->give($this->woodShop, self::hours([Weekday::Monday, 10 * 60, 18 * 60], [Weekday::Tuesday, 10 * 60, 18 * 60]));

        $this->assertTrue($this->ask($this->saw)->allowed);
        $this->assertTrue($this->ask($this->metalShop, $this->noon->setTime(20, 0))->allowed, 'The wood shop\'s hours hold only inside it.');
        $night = $this->ask($this->finishing, $this->noon->setTime(19, 0));
        $morning = $this->ask($this->saw, $this->noon->setTime(9, 0));
        $late = $this->ask($this->lathe, $this->noon->setTime(22, 0));

        $this->assertEquals([[AccessReason::OutsideHours], $this->noon->modify('+1 day')->setTime(10, 0)], [$night->reasons, $night->opensAt], 'Inside the wood shop, outside its hours, until it and the building are both open.');
        $this->assertEquals([[AccessReason::OutsideHours], $this->noon->setTime(10, 0)], [$morning->reasons, $morning->opensAt], 'A tool in it, before it opens.');
        $this->assertEquals([[AccessReason::OutsideHours], $this->noon->modify('+1 day')->setTime(8, 0)], [$late->reasons, $late->opensAt], 'The building\'s hours, above the metal shop.');
    }

    public function test_where_nothing_opens_within_seven_days_the_answer_says_none_and_to_ask_an_admin(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [], [], self::hours([Weekday::Monday, 9 * 60, 12 * 60]))];
        $this->steps->hours->give($this->woodShop, self::hours([Weekday::Monday, 13 * 60, 17 * 60]));

        $result = $this->ask($this->saw);

        $this->assertSame([[AccessReason::OutsideHours], null], [$result->reasons, $result->opensAt]);
        $this->assertSame(['Outside hours', 'Ask an admin'], self::lines($result, $this->noon));
    }

    public function test_a_period_to_24_00_and_a_night_written_as_two_periods_hold_across_midnight(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [], [], self::hours([Weekday::Monday, 22 * 60, WeeklyPeriod::MINUTES_A_DAY], [Weekday::Tuesday, 0, 6 * 60]))];

        $this->assertTrue($this->ask($this->saw, $this->noon->setTime(23, 59, 59))->allowed);
        $this->assertTrue($this->ask($this->saw, $this->noon->modify('+1 day')->setTime(0, 0))->allowed);
        $this->assertTrue($this->ask($this->saw, $this->noon->modify('+1 day')->setTime(5, 59))->allowed);
        $this->assertSame([AccessReason::OutsideHours], $this->ask($this->saw, $this->noon->modify('+1 day')->setTime(6, 0))->reasons);
    }

    public function test_the_moment_asked_about_past_or_to_come_is_the_one_the_plans_and_the_hours_are_read_at(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [], [], self::hours([Weekday::Monday, 9 * 60, 17 * 60]))];
        $past = $this->noon->modify('-14 days');
        $toCome = $this->noon->modify('+14 days')->setTime(18, 0);

        $this->assertTrue($this->ask($this->saw, $past)->allowed);
        $this->assertSame($toCome->modify('+7 days')->setTime(9, 0)->getTimestamp(), $this->ask($this->saw, $toCome)->opensAt?->getTimestamp());
        $this->assertEquals([$past, $toCome], $this->steps->plans->askedAt);
    }

    public function test_one_of_two_memberships_that_covers_the_place_lets_the_person_in_in_either_order(): void
    {
        $wood = ScriptedAccessPlans::grant(MembershipStatus::Good, [2], [1]);
        $metal = ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1]);

        foreach ([[$wood, $metal], [$metal, $wood]] as $grants) {
            $this->steps->plans->grants = $grants;

            $this->assertTrue($this->ask($this->saw)->allowed);
            $this->assertTrue($this->ask($this->lathe)->allowed);
            $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($this->loose)->reasons);
        }
    }

    public function test_good_standing_is_taken_before_grace_and_the_payment_is_overdue_only_from_grace_that_allows(): void
    {
        $daytime = self::hours([Weekday::Monday, 9 * 60, 17 * 60]);
        $cases = [
            'good and grace both allow' => [[ScriptedAccessPlans::grant(MembershipStatus::Grace), ScriptedAccessPlans::grant()], null],
            'grace alone covers the place' => [[ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1]), ScriptedAccessPlans::grant(MembershipStatus::Grace, [2], [1])], AccessNotice::PaymentOverdue],
            'good covers it, outside its hours' => [[ScriptedAccessPlans::grant(MembershipStatus::Good, [], [], $daytime), ScriptedAccessPlans::grant(MembershipStatus::Grace)], AccessNotice::PaymentOverdue],
            'grace covers it, outside its hours' => [[ScriptedAccessPlans::grant(MembershipStatus::Grace, [], [], $daytime), ScriptedAccessPlans::grant()], null],
        ];

        foreach ($cases as $case => [$grants, $notice]) {
            $this->steps->plans->grants = $grants;

            $result = $this->ask($this->saw, $this->noon->setTime(20, 0));

            $this->assertSame([true, $notice], [$result->allowed, $result->notice], $case);
        }
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Grace, [], [], $daytime)];
        $this->assertSame([AccessReason::OutsideHours], $this->ask($this->saw, $this->noon->setTime(20, 0))->reasons, 'Grace that does not allow tells nothing of the payment.');
    }

    public function test_good_standing_or_grace_with_nothing_granted_is_refused_as_no_membership(): void
    {
        $this->steps->plans->grants = [];

        foreach ([MembershipStatus::Good, MembershipStatus::Grace] as $standing) {
            $this->statuses->standing = $standing;

            $this->assertSame([AccessReason::NoMembership], $this->ask($this->saw)->reasons);
        }
    }

    public function test_the_plans_are_read_only_for_good_standing_or_grace_and_a_suspension_is_still_the_one_reason(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1])];
        $expected = [
            [MembershipStatus::Suspended, [AccessReason::Suspended]],
            [MembershipStatus::Pending, [AccessReason::MembershipPending]],
            [MembershipStatus::Lapsed, [AccessReason::MembershipLapsed]],
            [MembershipStatus::Ended, [AccessReason::NoMembership]],
            [null, [AccessReason::NoMembership]],
        ];

        foreach ($expected as [$standing, $reasons]) {
            $this->statuses->standing = $standing;

            $this->assertSame($reasons, $this->ask($this->saw)->reasons);
        }
        $this->assertSame([], $this->steps->plans->askedAt);
        $this->assertSame([], $this->steps->hours->asked);
    }

    public function test_a_registration_lets_in_a_member_the_plan_refused_and_is_never_held_to_the_hours(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1], self::hours([Weekday::Monday, 9 * 60, 10 * 60]))];
        $this->steps->hours->give($this->woodShop, self::hours([Weekday::Tuesday, 9 * 60, 10 * 60]));
        $this->certifications->asked = new PlaceCertifications([self::certification(5)], []);

        $this->assertSame([AccessReason::PlanNotValidHere, AccessReason::CertificationMissing], $this->ask($this->saw)->reasons, 'Without a registration.');
        $this->registrations->confirmed = [$this->registration()];
        $here = $this->ask($this->saw);
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [2], [1], self::hours([Weekday::Monday, 9 * 60, 10 * 60]))];
        $outside = $this->ask($this->saw);

        $this->assertTrue($here->allowed, 'A registration lets in a member whose plan does not include the place, and passes step 7.');
        $this->assertTrue($outside->allowed, 'And one outside the plan\'s hours and the wood shop\'s.');
        $this->registrations->confirmed = [$this->registration(RegistrationState::Canceled)];
        $this->assertSame([AccessReason::OutsideHours, AccessReason::CertificationMissing], $this->ask($this->saw)->reasons, 'A registration that does not hold leaves step 4\'s reason.');
    }

    public function test_a_session_pass_reads_no_plan_and_no_areas_hours(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1], self::hours([Weekday::Tuesday, 9 * 60, 10 * 60]))];
        $this->steps->hours->give($this->woodShop, self::hours([Weekday::Tuesday, 9 * 60, 10 * 60]));
        $this->registrations->passes[7] = $this->registration();

        foreach ([MembershipStatus::Good, MembershipStatus::Grace, null] as $standing) {
            $this->statuses->standing = $standing;

            $this->assertTrue($this->decision->decide(new AccessQuestion(new Person, $this->noon, true, null, AccessCredentialType::SessionPass, 7, $this->saw, $this->chainOf($this->saw)))->allowed);
        }
        $this->assertSame([[], []], [$this->steps->plans->askedAt, $this->steps->hours->asked]);
    }

    public function test_step_4s_reasons_come_after_out_of_service_and_in_use_and_before_the_agreements_age_and_certifications(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [4], [1])];
        $this->steps->agreements->notCurrentInOne();
        $this->steps->ages->band = new AgeBand(0, 16);
        $this->steps->ageLines->lines = [new AgeLineInForce(new AgeBand(0, 16), AgeLine::NotAtAll, AgeLine::NotAtAll, null), new AgeLineInForce(new AgeBand(16, null), AgeLine::Alone, AgeLine::Alone, null)];
        $this->certifications->asked = new PlaceCertifications([self::certification(5)], []);

        $result = $this->decision->decide(new AccessQuestion(new Person, $this->noon, false, null, AccessCredentialType::Badge, 3, $this->saw, $this->chainOf($this->saw), true));
        $this->steps->plans->grants = [ScriptedAccessPlans::grant(MembershipStatus::Good, [], [], self::hours([Weekday::Tuesday, 9 * 60, 10 * 60]))];
        $hours = $this->ask($this->saw);

        $this->assertSame([AccessReason::OutOfService, AccessReason::InUse, AccessReason::PlanNotValidHere, AccessReason::AgreementMissing, AccessReason::AgeLimit, AccessReason::CertificationMissing], $result->reasons);
        $this->assertNull($result->opensAt, 'A place out of service says nothing of when it opens.');
        $this->assertSame([AccessReason::OutsideHours, AccessReason::AgreementMissing, AccessReason::AgeLimit, AccessReason::CertificationMissing], $hours->reasons);
        $this->assertEquals($this->noon->modify('+1 day')->setTime(9, 0), $hours->opensAt, 'The first reason says when it opens.');
        $this->assertSame(['Outside hours', 'From Tue 9:00 am'], self::lines($hours, $this->noon));
    }

    public function test_the_chain_the_asker_read_is_the_one_the_agreements_are_asked_at_and_no_place_asks_the_empty_one(): void
    {
        $this->steps->plans->grants = [ScriptedAccessPlans::grant()];
        $chain = $this->chainOf($this->saw);

        $this->assertTrue($this->decision->decide(new AccessQuestion(new Person, $this->noon, true, null, AccessCredentialType::Badge, 3, $this->saw, $chain))->allowed);
        $this->assertSame([$this->saw], $this->steps->hours->asked, 'The areas\' hours are asked of the place.');
        $this->assertTrue($this->ask(null)->allowed);
        $this->assertSame([$chain, []], [$this->steps->agreements->chains[0], $this->steps->agreements->chains[1]->areas], 'The chain read once, by the asker; at no place, the empty chain.');
    }

    /**
     * Ask about a member's badge at a place, with its chain, at a moment.
     *
     * @param  Tool|Area|null  $place  Where the reader is; null for nowhere.
     * @param  ?\DateTimeImmutable  $at  The moment; null for noon on the Monday.
     */
    private function ask(Tool|Area|null $place, ?\DateTimeImmutable $at = null): AccessResult
    {
        return $this->decision->decide(new AccessQuestion(new Person, $at ?? $this->noon, true, null, AccessCredentialType::Badge, 3, $place, $place === null ? null : $this->chainOf($place)));
    }

    /**
     * A place's chain, as an asker reads it.
     *
     * @param  Tool|Area  $place  The place.
     */
    private function chainOf(Tool|Area $place): AreaChain
    {
        $areas = [1 => $this->building, 2 => $this->woodShop, 3 => $this->finishing, 4 => $this->metalShop];
        $start = $place instanceof Area ? $place : ($place->area_id === null ? null : $areas[$place->area_id]);

        return $start === null ? new AreaChain([]) : AreaChain::of($start, $areas);
    }

    /**
     * A registration whose class names the saw, two hours long from noon on the Monday.
     *
     * @param  RegistrationState  $state  Where it stands.
     */
    private function registration(RegistrationState $state = RegistrationState::Confirmed): RegistrationAccess
    {
        return new RegistrationAccess(1, $state, false, false, true, new SessionAccess([], [11 => false], 900, 900, false), new TimeSpan($this->noon, $this->noon->modify('+2 hours')), [], null);
    }

    /**
     * The two lines of an answer, at the moment of the check.
     *
     * @param  AccessResult  $result  The answer.
     * @param  \DateTimeImmutable  $now  The moment of the check.
     * @return list<string>
     */
    private static function lines(AccessResult $result, \DateTimeImmutable $now): array
    {
        $lines = AccessWords::of($result, '', '', null, $now);

        return [$lines->line1, $lines->line2];
    }

    /**
     * Hours of some periods.
     *
     * @param  array{0: Weekday, 1: int, 2: int}  ...$periods  Each period's day and the minutes it opens and closes.
     */
    private static function hours(array ...$periods): WeeklyHours
    {
        return WeeklyHours::of(array_map(static fn (array $period): WeeklyPeriod => new WeeklyPeriod($period[0], $period[1], $period[2]), array_values($periods)));
    }

    /**
     * A certification with a row key, granted by no program.
     *
     * @param  int  $key  Its row key.
     */
    private static function certification(int $key): Certification
    {
        $certification = new Certification;
        $certification->id = $key;
        $certification->name = CertificationSamples::CERTIFICATIONS['tableSaw'][0];
        $certification->setRelation('program', null);
        $certification->setRelation('refresherProgram', null);

        return $certification;
    }

    /**
     * An area with a row key, inside another or at the top.
     *
     * @param  int  $key  Its row key.
     * @param  ?int  $parent  The area it is inside; null for the top.
     */
    private static function area(int $key, ?int $parent): Area
    {
        $area = new Area;
        $area->id = $key;
        $area->parent_id = $parent;

        return $area;
    }

    /**
     * A tool with a row key, in an area or in none.
     *
     * @param  int  $key  Its row key.
     * @param  ?int  $area  The area it is in, by row key; null for none.
     */
    private static function tool(int $key, ?int $area): Tool
    {
        $tool = new Tool;
        $tool->id = $key;
        $tool->area_id = $area;

        return $tool;
    }
}
