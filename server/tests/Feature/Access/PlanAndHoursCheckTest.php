<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Memberships\Memberships;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\ClassRequests\Weekday;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Models\Areas\Area;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Areas\AreaHours;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanService;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\ActedBy;
use App\Support\Areas\AreaChain;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SettingFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Certifications\CertificationsTestCase;
use Tests\Support\Badges\BadgeCodes;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * Step 4 of the one decision with what a plan grants and the hours (docs/design.md ACC-2, ACC-3, ACC-16,
 * MEM-3, MEM-6), end to end: through the decider with its real reads of the plans, the areas and the hours,
 * and through a reader's check and a tool's read, the clock stopped. With nothing set everyone comes in as
 * before; a granted area lets a member into itself, what is inside it and the areas above it, and not
 * beside it; a plan whose areas are all retired grants none; a household's member is held to its plan; the
 * plan's hours and an area's hours above the place refuse `outsideHours` with when it next opens; grace
 * is told only where it is grace that lets the person in; and the step costs the same however many
 * memberships and however deep the place.
 */
final class PlanAndHoursCheckTest extends CertificationsTestCase
{
    /**
     * The statements one decision at a tool makes, its chain given as a check gives it: the standing's reads,
     * what the plans grant from it (the plan on the day, read as the changes of plan and the plans, the
     * plans' areas and their hours), the hours of the tool's areas, the agreements its areas list in one
     * statement and the person's signatures of them, and the age lines' and the certifications' reads.
     */
    private const int STATEMENTS_OF_A_DECISION_AT_A_TOOL = 27;

    /** @var array{person: Person, headers: array<string, string>} */
    private array $keeper;

    private MembershipFixture $memberships;

    /** Each person's badge, a phone enrolled for them at their first code. */
    private ?BadgeCodes $badges = null;

    /** The currency stored before a test set one, or null where none was stored; unset where the test set none. */
    private ?string $currencyBefore = null;

    /** Whether the test set the currency. */
    private bool $currencySet = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->keeper = $this->keeper();
        $this->memberships = $this->app->make(MembershipFixture::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The stored settings outlive a test: the currency set here is put back, so no later test reads it.
        if ($this->currencySet) {
            if ($this->currencyBefore !== null) {
                $this->app->make(SettingFixture::class)->set(SystemSettings::ORGANIZATION_CURRENCY, $this->currencyBefore);
            } elseif (($declaration = $this->app->make(SettingsStore::class)->declared(SystemSettings::ORGANIZATION_CURRENCY)) !== null) {
                DB::transaction(fn (): bool|Refusal => $this->app->make(SettingsStore::class)->unset($declaration));
            }
        }
        parent::tearDown();
    }

    public function test_with_nothing_set_everyone_gets_in_as_before(): void
    {
        $building = $this->area($this->keeper['headers']);
        $shop = $this->area($this->keeper['headers'], $building);
        $saw = $this->tool($this->keeper['headers'], $shop);
        $good = $this->member();
        $grace = $this->member(through: -3);
        $readers = [$this->readerAt('area', $shop), $this->readerAt('tool', $saw), $this->reader($this->keeper['headers'])['key']];

        foreach ($readers as $reader) {
            $this->assertSame([true, 'Go ahead'], $this->lines($this->scan($good, $reader), 'allowed', 'line2'));
            $this->assertSame([true, 'Payment overdue'], $this->lines($this->scan($grace, $reader), 'allowed', 'line2'));
        }
        // Moments to come, since the agreement was signed now.
        $tomorrow = $this->local()->setTime(0, 0)->modify('+1 day');
        $sunday = $tomorrow->modify('next sunday')->setTime(12, 0);
        foreach ([$tomorrow->setTime(3, 0), $tomorrow->setTime(12, 0), $tomorrow->setTime(22, 0), $sunday] as $at) {
            foreach ([$this->areaOf($shop), $this->areaOf($building), $this->toolOf($saw), null] as $place) {
                $answer = $this->ask($good, $place, $at);
                $this->assertSame([true, null], [$answer->allowed, $answer->notice], $at->format('D H:i'));
                $graceAnswer = $this->ask($grace, $place, $at);
                $this->assertSame([true, AccessNotice::PaymentOverdue], [$graceAnswer->allowed, $graceAnswer->notice], $at->format('D H:i'));
            }
        }
    }

    public function test_a_granted_area_lets_a_member_into_it_what_is_inside_it_and_the_areas_above_it_and_not_beside_it_nor_at_hardware_located_nowhere(): void
    {
        $building = $this->area($this->keeper['headers']);
        $wood = $this->area($this->keeper['headers'], $building);
        $finishing = $this->area($this->keeper['headers'], $wood);
        $metal = $this->area($this->keeper['headers'], $building);
        $saw = $this->tool($this->keeper['headers'], $wood);
        $lathe = $this->tool($this->keeper['headers'], $metal);
        $loose = $this->tool($this->keeper['headers']);
        $plan = $this->memberships->plan();
        $this->grants($plan, $wood);
        $member = $this->member($plan);
        $expected = [
            'the wood shop' => [$this->areaOf($wood), true],
            'an area inside it' => [$this->areaOf($finishing), true],
            'a tool inside it' => [$this->toolOf($saw), true],
            'the building, the way in' => [$this->areaOf($building), true],
            'the metal shop beside it' => [$this->areaOf($metal), false],
            'a tool beside it' => [$this->toolOf($lathe), false],
            'a tool in no area' => [$this->toolOf($loose), false],
            'hardware located nowhere' => [null, false],
        ];

        foreach ($expected as $where => [$place, $allowed]) {
            $this->assertSame($allowed ? [] : [AccessReason::PlanNotValidHere], $this->ask($member, $place)->reasons, $where);
        }
        $this->assertSame(['planNotValidHere', 'Not on your plan', 'Ask about plans'], $this->lines($this->scan($member, $this->readerAt('area', $metal))));
        $this->assertTrue($this->scan($member, $this->readerAt('area', $building))->json('allowed'));
        $this->assertSame([false, ['planNotValidHere']], [$this->yours($member, $lathe)->json('yours.allowed'), $this->yours($member, $lathe)->json('yours.reasons')], 'A tool\'s read gives the reason.');
    }

    public function test_a_plan_whose_areas_are_all_retired_grants_none_of_them(): void
    {
        $building = $this->area($this->keeper['headers']);
        $annex = $this->area($this->keeper['headers'], $building);
        $plan = $this->memberships->plan();
        $this->grants($plan, $annex);
        $member = $this->member($plan);
        $this->assertTrue($this->ask($member, $this->areaOf($building))->allowed);

        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$annex, headers: $this->keeper['headers'])->assertStatus(200);

        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($member, $this->areaOf($building))->reasons, 'Nothing is reached through a retired area.');
        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($member, $this->areaOf($this->area($this->keeper['headers'])))->reasons, 'And it is no plan of every area.');
        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($member, null)->reasons, 'Nor at hardware located nowhere.');
    }

    public function test_a_households_member_is_held_to_its_plan(): void
    {
        $wood = $this->area($this->keeper['headers']);
        $metal = $this->area($this->keeper['headers']);
        $family = $this->memberships->family();
        $this->grants($this->planOf($family['membership']), $wood);
        $this->app->make(SignedAgreementFixture::class)->current($family['adult']);

        $this->assertTrue($this->ask($family['adult'], $this->areaOf($wood))->allowed);
        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($family['adult'], $this->areaOf($metal))->reasons);
    }

    public function test_outside_the_plans_hours_is_refused_with_when_it_next_opens_at_a_reader_and_in_a_tools_read(): void
    {
        $shop = $this->area($this->keeper['headers']);
        $saw = $this->tool($this->keeper['headers'], $shop);
        $plan = $this->memberships->plan();
        $opens = $this->local()->setTime(0, 0)->modify('+3 days');
        $this->hours($plan, [self::weekdayOf($opens), 0, WeeklyPeriod::MINUTES_A_DAY]);
        $member = $this->member($plan);

        $answer = $this->ask($member, $this->areaOf($shop));
        $this->assertEquals([[AccessReason::OutsideHours], $opens], [$answer->reasons, $answer->opensAt]);
        $this->assertTrue($this->ask($member, $this->areaOf($shop), $opens)->allowed, 'From the minute it opens.');
        $this->assertSame([AccessReason::OutsideHours], $this->ask($member, $this->areaOf($shop), $opens->modify('+1 day'))->reasons, 'Up to the minute it closes.');
        $this->assertSame(['outsideHours', 'Outside hours', 'From '.$opens->format('D').' 12:00 am'], $this->lines($this->scan($member, $this->readerAt('area', $shop))));
        $this->assertSame(['outsideHours'], $this->yours($member, $saw)->json('yours.reasons'));
    }

    public function test_outside_the_hours_of_an_area_above_the_place_is_refused_and_where_nothing_opens_to_ask_an_admin(): void
    {
        $building = $this->area($this->keeper['headers']);
        $shop = $this->area($this->keeper['headers'], $building);
        $saw = $this->tool($this->keeper['headers'], $shop);
        $member = $this->member();
        $now = $this->local();
        $tomorrow = $now->setTime(0, 0)->modify('+1 day');
        $this->areaHours($building, [self::weekdayOf($tomorrow), 9 * 60, 17 * 60]);

        $answer = $this->ask($member, $this->toolOf($saw));
        $this->assertEquals([[AccessReason::OutsideHours], $tomorrow->setTime(9, 0)], [$answer->reasons, $answer->opensAt], 'A tool two levels inside the building.');
        $this->assertTrue($this->ask($member, $this->toolOf($saw), $tomorrow->setTime(9, 0))->allowed);

        $plan = $this->memberships->plan();
        $this->hours($plan, [self::weekdayOf($tomorrow), 17 * 60, 18 * 60]);
        $evening = $this->member($plan);
        $never = $this->ask($evening, $this->areaOf($shop));
        $this->assertSame([[AccessReason::OutsideHours], null], [$never->reasons, $never->opensAt]);
        $this->assertSame(['outsideHours', 'Outside hours', 'Ask an admin'], $this->lines($this->scan($evening, $this->readerAt('area', $shop))));
        $this->assertTrue($this->ask($evening, null, $tomorrow->setTime(17, 30))->allowed, 'At no place no area\'s hours are asked.');
    }

    public function test_good_standing_is_taken_before_grace_which_is_told_only_where_it_lets_the_person_in(): void
    {
        $wood = $this->area($this->keeper['headers']);
        $metal = $this->area($this->keeper['headers']);
        $woodPlan = $this->memberships->plan();
        $metalPlan = $this->memberships->plan();
        $this->grants($woodPlan, $wood);
        $this->grants($metalPlan, $metal);
        $person = $this->member($woodPlan, through: -3);
        $this->membership($person, $metalPlan, 20);

        $atWood = $this->ask($person, $this->areaOf($wood));
        $atMetal = $this->ask($person, $this->areaOf($metal));

        $this->assertSame([true, AccessNotice::PaymentOverdue], [$atWood->allowed, $atWood->notice], 'Only the membership in grace covers the wood shop.');
        $this->assertSame([true, null], [$atMetal->allowed, $atMetal->notice]);
        $this->assertSame([true, 'Payment overdue'], $this->lines($this->scan($person, $this->readerAt('area', $wood)), 'allowed', 'line2'));
    }

    public function test_the_plan_on_the_organizations_day_counts_so_a_plan_changed_today_grants_what_the_new_plan_does(): void
    {
        $this->inCurrency('USD');
        $wood = $this->area($this->keeper['headers']);
        $metal = $this->area($this->keeper['headers']);
        $woodPlan = $this->memberships->plan();
        $metalPlan = $this->accepted($this->app->make(PlanService::class)->create(new NewPlan(name: 'Sample Plan '.$this->ids->next()->value, price: new Money(1500, 'USD'), term: PlanTerm::Monthly, peopleCovered: 1, gracePeriodSeconds: MembershipFixture::GRACE_DAYS * Plan::SECONDS_A_DAY, needsApproval: false, publicCanBuy: true)));
        $this->grants($woodPlan, $wood);
        $this->grants($metalPlan, $metal);
        $person = $this->app->make(PersonFixture::class)->person();
        $membership = $this->membership($person, $woodPlan, 20);
        $changes = $this->app->make(MembershipPlanChanges::class);
        $this->accepted($changes->change($membership, $metalPlan, PlanChangeTimeframe::TermEnd, $this->memberships->day(21), null, ShownPlanChange::of($changes, $membership, $metalPlan, PlanChangeTimeframe::TermEnd), ActedBy::person($this->keeper['person']), true, true));

        $this->app->make(SignedAgreementFixture::class)->current($person);
        $this->travelTo(CarbonImmutable::now()->addDays(21));
        $today = $this->local()->setTime(0, 0);

        $this->assertTrue($this->ask($person, $this->areaOf($metal))->allowed, 'Today the membership is on the metal shop\'s plan.');
        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($person, $this->areaOf($wood))->reasons);
        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($person, $this->areaOf($metal), $today->modify('-1 second'))->reasons, 'Yesterday it was on the wood shop\'s.');
    }

    public function test_a_membership_that_ends_today_grants_nothing_after_its_end(): void
    {
        $wood = $this->area($this->keeper['headers']);
        $metal = $this->area($this->keeper['headers']);
        $woodPlan = $this->memberships->plan();
        $metalPlan = $this->memberships->plan();
        $this->grants($woodPlan, $wood);
        $this->grants($metalPlan, $metal);
        $person = $this->member($metalPlan);
        $ending = $this->membership($person, $woodPlan, 20);
        $this->accepted($this->app->make(Memberships::class)->end($ending, $this->memberships->day(0), 'Sample end.', ActedBy::person($this->keeper['person'])));
        $tomorrow = $this->local()->setTime(0, 0)->modify('+1 day');

        $this->assertTrue($this->ask($person, $this->areaOf($wood))->allowed, 'Its last day is today.');
        $this->assertSame([AccessReason::PlanNotValidHere], $this->ask($person, $this->areaOf($wood), $tomorrow)->reasons, 'After its end only the other membership grants, and not the wood shop.');
        $this->assertTrue($this->ask($person, $this->areaOf($metal), $tomorrow)->allowed);
    }

    public function test_the_step_costs_the_same_for_one_membership_as_for_three_for_a_chain_of_one_area_as_for_four_and_for_three_agreements_as_for_one(): void
    {
        $counts = [];
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements++;
        });
        $signedAgreements = $this->app->make(SignedAgreementFixture::class);
        foreach ([[1, 1, 1], [3, 1, 1], [1, 4, 1], [1, 3, 3]] as [$memberships, $levels, $listing]) {
            $chain = $this->chain($this->keeper['headers'], $levels);
            $tool = $this->tool($this->keeper['headers'], $chain[$levels - 1]);
            // One agreement on each of the first levels that list one, the top first.
            $listed = [];
            for ($level = 0; $level < $listing; $level++) {
                $listed[] = $agreement = $signedAgreements->agreement();
                $signedAgreements->requireOn($this->areaOf($chain[$level]), $agreement);
            }
            foreach ($chain as $area) {
                $this->areaHours($area, [Weekday::Monday, 0, 60], [Weekday::Tuesday, 0, 60]);
            }
            $plans = [];
            for ($made = 0; $made < $memberships; $made++) {
                $plans[] = $plan = $this->memberships->plan();
                $this->grants($plan, $chain[0]);
                $this->hours($plan, [Weekday::Wednesday, 0, 60]);
            }
            $person = $this->member($plans[0]);
            foreach (array_slice($listed, 1) as $agreement) {
                $signedAgreements->sign($agreement, $person);
            }
            foreach (array_slice($plans, 1) as $plan) {
                $this->membership($person, $plan, 20);
            }
            $place = $this->toolOf($tool);
            $question = new AccessQuestion($person, CarbonImmutable::now()->toDateTimeImmutable(), true, null, AccessCredentialType::Badge, 1, $place, $this->chainOf($place));
            $decision = $this->app->make(AccessDecision::class);
            // Once first, so that nothing read once for a run, such as a setting, is counted.
            $this->assertSame([AccessReason::OutsideHours], $decision->decide($question)->reasons);
            $before = $statements;
            $decision->decide($question);
            $counts["{$memberships} memberships, {$levels} levels, {$listing} agreements"] = $statements - $before;
        }

        $this->assertSame(array_fill_keys(array_keys($counts), self::STATEMENTS_OF_A_DECISION_AT_A_TOOL), $counts);
    }

    /**
     * A person on a plan, in good standing or grace, current in the agreement and every agreement the areas at
     * the top list.
     *
     * @param  ?Plan  $plan  The plan; one of its own when null.
     * @param  int  $through  The last paid day, in days from today: 20 for good standing, -3 for grace.
     */
    private function member(?Plan $plan = null, int $through = 20): Person
    {
        $person = $this->app->make(PersonFixture::class)->person();
        $this->membership($person, $plan ?? $this->memberships->plan(), $through);
        $this->app->make(SignedAgreementFixture::class)->current($person);

        return $person;
    }

    /**
     * Open a membership of a person on a plan, paid from some days before today.
     *
     * @param  Person  $person  The holder.
     * @param  Plan  $plan  The plan.
     * @param  int  $through  The last paid day, in days from today.
     */
    private function membership(Person $person, Plan $plan, int $through): Membership
    {
        $memberships = $this->app->make(Memberships::class);
        $membership = $memberships->open(new NewMembership($person, $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->memberships->day($through - 30), $this->memberships->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * Set the organization's currency, kept to be put back.
     *
     * @param  string  $currency  The currency.
     */
    private function inCurrency(string $currency): void
    {
        $this->currencyBefore = DB::table('settings')->where('name', SystemSettings::ORGANIZATION_CURRENCY)->exists() ? $this->app->make(StoredSettings::class)->storedText(SystemSettings::ORGANIZATION_CURRENCY) : null;
        $this->currencySet = true;
        $this->app->make(SettingFixture::class)->set(SystemSettings::ORGANIZATION_CURRENCY, $currency);
        $this->app->make(StoredSettings::class)->refresh();
    }

    /**
     * What a service answered, where it must not refuse.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $answer  The answer.
     * @return TAnswer
     */
    private function accepted(object $answer): object
    {
        $this->assertNotInstanceOf(Refusal::class, $answer, $answer instanceof Refusal ? $answer->devMessage : '');

        return $answer;
    }

    /**
     * The plan a membership is on.
     *
     * @param  Membership  $membership  The membership.
     */
    private function planOf(Membership $membership): Plan
    {
        return (new Plan)->newQuery()->whereKey($membership->plan_id)->firstOrFail();
    }

    /**
     * Set the areas a plan grants.
     *
     * @param  Plan  $plan  The plan.
     * @param  string  ...$areaIds  The areas.
     */
    private function grants(Plan $plan, string ...$areaIds): void
    {
        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(areaIds: array_values($areaIds))));
    }

    /**
     * Set a plan's hours.
     *
     * @param  Plan  $plan  The plan.
     * @param  array{0: Weekday, 1: int, 2: int}  ...$periods  Each period's day and the minutes it opens and closes.
     */
    private function hours(Plan $plan, array ...$periods): void
    {
        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(hours: self::weekly($periods))));
    }

    /**
     * Set an area's hours.
     *
     * @param  string  $areaId  The area.
     * @param  array{0: Weekday, 1: int, 2: int}  ...$periods  Each period's day and the minutes it opens and closes.
     */
    private function areaHours(string $areaId, array ...$periods): void
    {
        $this->assertInstanceOf(Area::class, $this->app->make(AreaHours::class)->set($this->areaOf($areaId), self::weekly($periods)));
    }

    /**
     * Weekly hours of some periods.
     *
     * @param  array<array{0: Weekday, 1: int, 2: int}>  $periods  Each period's day and the minutes it opens and closes.
     */
    private static function weekly(array $periods): WeeklyHours
    {
        return WeeklyHours::of(array_map(static fn (array $period): WeeklyPeriod => new WeeklyPeriod($period[0], $period[1], $period[2]), array_values($periods)));
    }

    /**
     * Now, on the organization's clock.
     */
    private function local(): \DateTimeImmutable
    {
        return CarbonImmutable::now()->toDateTimeImmutable()->setTimezone($this->app->make(MembershipDays::class)->zone());
    }

    /**
     * The weekday of a moment as it shows it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function weekdayOf(\DateTimeImmutable $at): Weekday
    {
        return Weekday::from(strtolower($at->format('l')));
    }

    /**
     * Ask the decider about a person's badge at a place, with its chain as a reader's check reads it.
     *
     * @param  Person  $person  The person.
     * @param  Tool|Area|null  $place  Where; null for nowhere.
     * @param  ?\DateTimeImmutable  $at  When; null for now.
     */
    private function ask(Person $person, Tool|Area|null $place, ?\DateTimeImmutable $at = null): AccessAnswer
    {
        return $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $at ?? CarbonImmutable::now()->toDateTimeImmutable(), true, null, AccessCredentialType::Badge, 1, $place, $place === null ? null : $this->chainOf($place)));
    }

    /**
     * A place's chain, read as the check reads it.
     *
     * @param  Tool|Area  $place  The place.
     */
    private function chainOf(Tool|Area $place): AreaChain
    {
        $start = $place instanceof Tool ? ($place->area_id === null ? null : $place->area) : $place;

        return $start === null ? new AreaChain([]) : $start->chain();
    }

    /**
     * A reader added, set up and located at a tool or an area: its key.
     *
     * @param  string  $type  `tool` or `area`.
     * @param  string  $placeId  The place.
     */
    private function readerAt(string $type, string $placeId): string
    {
        $reader = $this->reader($this->keeper['headers']);
        $this->locate($this->keeper['headers'], $reader['id'], $type, $placeId)->assertStatus(200);

        return $reader['key'];
    }

    /**
     * Scan a person's badge with start, as a reader does.
     *
     * @param  Person  $person  The person.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function scan(Person $person, string $key): TestResponse
    {
        $this->badges ??= $this->app->make(BadgeCodes::class);
        $answer = $this->callOperation('POST', '/api/v1/access/check', ['credential' => $this->badges->codeOf($person), 'action' => 'start'], $this->withKey($key))->assertStatus(200);
        // A check allowed at a tool opens a session, which its reader ends at once, so each scan is decided afresh.
        if ($answer->json('sessionId') !== '') {
            $this->callOperationFromRead('POST', '/api/v1/toolSessions/'.$answer->json('sessionId').'/end', [], $this->withKey($key))->assertStatus(204);
        }

        return $answer;
    }

    /**
     * A tool's read for a person signed in.
     *
     * @param  Person  $person  The person.
     * @param  string  $toolId  The tool.
     * @return TestResponse<Response>
     */
    private function yours(Person $person, string $toolId): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $this->callers->signedIn($person)['headers'])->assertStatus(200);
    }

    /**
     * Some fields of a reader's answer.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     * @param  string  ...$fields  The fields; the reason and the two lines where none are named.
     * @return list<mixed>
     */
    private function lines(TestResponse $answer, string ...$fields): array
    {
        return array_map(static fn (string $field): mixed => $answer->json($field), $fields === [] ? ['reason', 'line1', 'line2'] : array_values($fields));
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
