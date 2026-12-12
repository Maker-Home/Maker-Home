<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipActivity;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Activity\ActivitySources;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Activity\ActivityLine;
use App\Support\Api\MergedBound;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * The membership lines of a person's activity (docs/design.md ADM-2, MEM-2, MEM-6, MEM-7, MEM-10, MEM-14,
 * P6), the clock stopped: a membership started, its plan changed, canceled, ended and lapsed, and the person
 * suspended and reinstated, each at its moment with its record and facts; a lapse worked out from the facts
 * standing reads, by a span's correction, never while a later span covers the day and never before its
 * moment; a household's membership started for a person on the day their place began; newest first, and
 * two pages that neither repeat nor skip a line worked out; a caller without the permission given no line
 * and the type not offered; a merged person's lines under the person kept; the page read in the same
 * number of statements however much the person has.
 */
final class MembershipActivityTest extends MembershipsTestCase
{
    use ReadsUnderMirrors;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
    }

    /**
     * Call an operation, as the base class does, forgetting the form request of the list after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListPersonActivityRequest::class);

        return $response;
    }

    public function test_a_lapsed_membership_started_and_lapsed_at_the_first_day_past_its_grace_with_the_span_that_ran_out(): void
    {
        $person = $this->people->person();
        $plan = $this->fixture->plan(graceDays: 5);
        $membership = $this->paid($person, $plan, -60, -30);

        $lines = $this->lines($person);

        $this->assertSame([MembershipActivity::Lapsed, MembershipActivity::Started], $this->whats($lines));
        $this->assertEquals($this->startOf(-24), $lines[0]->at, 'The first day past five days of grace.');
        $this->assertSame($this->period($membership)->public_id, $lines[0]->recordId->value);
        $this->assertSame(['membershipId' => $membership->public_id, 'planId' => $plan->public_id, 'plan' => $plan->name], ApiTestCase::withoutTags($lines[0]->details));
        $this->assertEquals($this->startOf(-60), $lines[1]->at);
        $this->assertSame($membership->public_id, $lines[1]->recordId->value);
        $this->assertSame(['membershipId' => $membership->public_id, 'planId' => $plan->public_id, 'plan' => $plan->name], ApiTestCase::withoutTags($lines[1]->details));
    }

    public function test_no_lapse_while_a_later_span_covers_the_day_and_none_before_its_moment(): void
    {
        $covered = $this->people->person();
        $membership = $this->paid($covered, $this->fixture->plan(), -60, -30);
        $this->accepted($this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->fixture->day(-20), $this->fixture->day(10), MembershipWriter::Payment));
        $inGrace = $this->people->person();
        $this->paid($inGrace, $this->fixture->plan(), -33, -3);

        $this->assertSame([MembershipActivity::Started], $this->whats($this->lines($covered)), 'A span begun within the grace keeps it from lapsing.');
        $this->assertSame([MembershipActivity::Started], $this->whats($this->lines($inGrace)), 'Its lapse is still to come.');
        $this->travelTo(CarbonImmutable::now()->addDays(12));
        $lines = $this->lines($inGrace);
        $this->assertSame([MembershipActivity::Lapsed, MembershipActivity::Started], $this->whats($lines), 'Once its moment has come.');
        $this->assertEquals($this->startOf(0), $lines[0]->at);
    }

    public function test_a_corrected_span_is_read_by_its_correction(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, $this->fixture->plan(), -60, -10);
        $this->assertSame([MembershipActivity::Started], $this->whats($this->lines($person)));

        $this->accepted($this->app->make(MembershipRepository::class)->correctPeriod($this->period($membership), $this->fixture->day(-30), MembershipWriter::Payment));

        $lines = $this->lines($person);
        $this->assertSame([MembershipActivity::Lapsed, MembershipActivity::Started], $this->whats($lines));
        $this->assertEquals($this->startOf(-15), $lines[0]->at, 'Fourteen days of grace after the corrected last paid day.');
        $this->assertSame($this->period($membership)->public_id, $lines[0]->recordId->value);
    }

    public function test_a_canceled_membership_is_canceled_at_its_moment_and_ends_only_once_its_last_day_has_passed(): void
    {
        $person = $this->people->person();
        $membership = $this->paid($person, $this->fixture->plan(), -10, 2);
        $this->accepted($this->app->make(MembershipRepository::class)->cancel($membership, ActedBy::person($person)));
        $canceledAt = $this->stored(Membership::class)->whereKey($membership->id)->sole()->canceled_at;

        $lines = $this->lines($person);

        $this->assertSame([MembershipActivity::Canceled, MembershipActivity::Started], $this->whats($lines));
        $this->assertEquals($canceledAt?->toDateTimeImmutable(), $lines[0]->at);
        $this->assertSame($membership->public_id, $lines[0]->recordId->value);
        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $later = $this->lines($person);
        $this->assertSame([MembershipActivity::Ended, MembershipActivity::Canceled, MembershipActivity::Started], $this->whats($later));
        $this->assertEquals($this->startOf(0), $later[0]->at, 'The day after its last paid day.');
    }

    public function test_an_ended_membership_ends_the_day_after_its_last_day_once_that_day_has_passed(): void
    {
        $person = $this->people->person();
        $admin = $this->people->person();
        $membership = $this->paid($person, $this->fixture->plan(), -10, 20);
        $this->accepted($this->app->make(MembershipRepository::class)->end($membership, $this->fixture->day(0), 'Ended for the activity.', ActedBy::person($admin)));

        $this->assertSame([MembershipActivity::Started], $this->whats($this->lines($person)), 'Its last day is today.');
        $this->travelTo(CarbonImmutable::now()->addDay());
        $lines = $this->lines($person);
        $this->assertSame([MembershipActivity::Ended, MembershipActivity::Started], $this->whats($lines));
        $this->assertEquals($this->startOf(0), $lines[0]->at);
        $this->assertSame($membership->public_id, $lines[0]->recordId->value);
        $this->assertStringNotContainsString('Ended for the activity.', json_encode(array_map(static fn (ActivityLine $line): array => $line->details, $lines), JSON_THROW_ON_ERROR), 'No reason is a fact.');
    }

    public function test_a_plan_change_is_a_line_once_it_took_effect_with_both_plans(): void
    {
        $person = $this->people->person();
        $admin = $this->people->person();
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $from = $this->planOf(2500);
        $to = $this->planOf(1500);
        $membership = $this->paid($person, $from, -10, 20);
        $change = $this->app->make(MembershipPlanChanges::class)->change($membership, $to, PlanChangeTimeframe::TermEnd, $this->fixture->day(21), null, ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $membership, $to, PlanChangeTimeframe::TermEnd), ActedBy::person($admin), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change, $change instanceof Refusal ? $change->devMessage : '');

        $this->assertSame([MembershipActivity::Started], $this->whats($this->lines($person)), 'Not before it takes effect.');
        $this->travelTo(CarbonImmutable::now()->addDays(21));
        $lines = $this->lines($person);
        $this->assertSame(MembershipActivity::PlanChanged, $lines[0]->what);
        $this->assertEquals($this->startOf(0), $lines[0]->at);
        $this->assertSame($change->public_id, $lines[0]->recordId->value);
        $this->assertSame(['membershipId' => $membership->public_id, 'planId' => $to->public_id, 'plan' => $to->name, 'fromPlan' => $from->name, 'toPlan' => $to->name], ApiTestCase::withoutTags($lines[0]->details));
    }

    public function test_a_households_membership_starts_for_a_person_on_the_day_their_place_began(): void
    {
        ['membership' => $membership, 'adult' => $adult] = $this->fixture->family();

        $lines = $this->lines($adult);

        $this->assertSame([MembershipActivity::Started], $this->whats($lines));
        $this->assertSame($membership->public_id, $lines[0]->recordId->value);
        $this->assertEquals($this->startOf(0), $lines[0]->at, 'Their place began today, after its span.');
    }

    public function test_a_suspension_and_its_reinstatement(): void
    {
        $person = $this->people->person();
        $suspension = $this->app->make(SuspensionRepository::class)->suspend($person, 'Suspended for the activity.', ActedBy::person($this->people->person()), CarbonImmutable::now()->addHour()->toDateTimeImmutable());
        $this->assertInstanceOf(Suspension::class, $suspension);

        $lines = $this->lines($person);
        $this->assertSame([MembershipActivity::Suspended], $this->whats($lines));
        $this->assertSame([$suspension->public_id, []], [$lines[0]->recordId->value, $lines[0]->details]);
        $this->travelTo(CarbonImmutable::now()->addHours(2));
        $later = $this->lines($person);
        $this->assertSame([MembershipActivity::Reinstated, MembershipActivity::Suspended], $this->whats($later));
        $this->assertEquals($suspension->ends_at?->toDateTimeImmutable(), $later[0]->at);
        $this->assertSame($suspension->public_id, $later[0]->recordId->value);
    }

    public function test_lines_come_newest_first_and_two_pages_neither_repeat_nor_skip_a_line_worked_out(): void
    {
        $person = $this->people->person();
        $this->paid($person, $this->fixture->plan(), -90, -70);
        $this->paid($person, $this->fixture->plan(), -60, -40);
        $this->paid($person, $this->fixture->plan(), -60, -40);
        $whole = $this->lines($person);
        $this->assertCount(6, $whole, 'Three started, three lapsed.');
        for ($i = 1; $i < count($whole); $i++) {
            $this->assertTrue($whole[$i - 1]->at > $whole[$i]->at || ($whole[$i - 1]->at == $whole[$i]->at && strcmp($whole[$i - 1]->recordId->value, $whole[$i]->recordId->value) > 0), 'Newest first, then the greater record.');
        }

        $seen = [];
        $bound = MergedBound::newest();
        for ($page = 0; $page < 10; $page++) {
            $lines = $this->source()->listLines($person, $bound, 1);
            if ($lines === []) {
                break;
            }
            $seen[] = $lines[0]->recordId->value.'/'.$lines[0]->what->value;
            $bound = MergedBound::afterLine($lines[0]->at, $lines[0]->recordId->value);
        }

        $this->assertSame(array_map(static fn (ActivityLine $line): string => $line->recordId->value.'/'.$line->what->value, $whole), $seen, 'One at a time, each once and in order.');

        $this->assertReadsUnderMirrors($this->source(), $person);
    }

    public function test_a_caller_without_the_permission_is_given_no_line_and_the_type_is_not_offered(): void
    {
        $person = $this->people->person();
        $this->paid($person, $this->fixture->plan(), -60, -30);
        // A role gives every permission of its level in an area, so the callers are keys given these alone.
        $without = $this->key([Permission::MembersActivityView, Permission::MembersPersonView]);
        $with = $this->key([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        $refused = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=membership', headers: $without);
        $shown = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=membership', headers: $with);

        $refused->assertStatus(200)->assertJsonPath('items', []);
        $this->assertNotContains('membership', (array) $refused->json('offeredTypes'));
        $shown->assertStatus(200)->assertJsonPath('items.*.what', ['lapsed', 'started'])->assertJsonPath('items.0.type', 'membership');
        $this->assertContains('membership', (array) $shown->json('offeredTypes'));
    }

    public function test_a_merged_persons_lines_are_under_the_person_kept(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $membership = $this->paid($merged, $this->fixture->plan(), -60, -30);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $lines = $this->lines($kept);
        $this->assertSame([MembershipActivity::Lapsed, MembershipActivity::Started], $this->whats($lines));
        $this->assertSame($membership->public_id, $lines[1]->recordId->value);
    }

    public function test_the_page_is_read_in_the_same_number_of_statements_however_much_the_person_has(): void
    {
        $few = $this->people->person();
        $this->paid($few, $this->fixture->plan(), -60, -30);
        $many = $this->people->person();
        foreach ([[-90, -70], [-60, -40], [-30, 10]] as [$from, $through]) {
            $membership = $this->paid($many, $this->fixture->plan(), $from, $through);
            $this->accepted($this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->fixture->day($through + 1), $this->fixture->day($through + 5), MembershipWriter::Payment));
        }
        $suspensions = $this->app->make(SuspensionRepository::class);
        $this->assertInstanceOf(Suspension::class, $suspensions->suspend($many, 'Counted.', ActedBy::person($this->people->person()), CarbonImmutable::now()->addMinute()->toDateTimeImmutable()));
        $this->travelTo(CarbonImmutable::now()->addMinutes(2));
        $this->assertInstanceOf(Suspension::class, $suspensions->suspend($many, 'Counted again.', ActedBy::person($this->people->person())));

        $counted = function (Person $person): int {
            $this->source()->listLines($person, MergedBound::newest(), 50);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->source()->listLines($person, MergedBound::newest(), 50);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $this->assertGreaterThanOrEqual(8, count($this->lines($many)), 'The second person has many lines.');
        $this->assertSame($counted($few), $counted($many));
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $made = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * The source of membership lines, as the activity part holds it.
     */
    private function source(): ActivitySource
    {
        return $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Membership);
    }

    /**
     * A person's membership lines, newest first.
     *
     * @param  Person  $person  The person.
     * @return list<ActivityLine>
     */
    private function lines(Person $person): array
    {
        return $this->source()->listLines($person, MergedBound::newest(), 50);
    }

    /**
     * What each line says happened.
     *
     * @param  list<ActivityLine>  $lines  The lines.
     * @return list<\BackedEnum>
     */
    private function whats(array $lines): array
    {
        return array_map(static fn (ActivityLine $line): \BackedEnum => $line->what, $lines);
    }

    /**
     * The first moment of a day counted from today, in the organization's time zone.
     *
     * @param  int  $days  How many days on.
     */
    private function startOf(int $days): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->startOf($this->fixture->day($days));
    }

    /**
     * A membership of one person with one paid span, from and to days counted from today.
     *
     * @param  Person  $holder  Who holds it.
     * @param  Plan  $plan  The plan.
     * @param  int  $from  The span's first day.
     * @param  int  $through  Its last paid day.
     */
    private function paid(Person $holder, Plan $plan, int $from, int $through): Membership
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $this->accepted($memberships->create(new NewMembership($holder, $plan)));
        $this->accepted($memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * The first span of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function period(Membership $membership): MembershipPeriod
    {
        return $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->firstOrFail();
    }

    /**
     * A monthly plan for one person at a price.
     *
     * @param  int  $price  Its price in minor units.
     */
    private function planOf(int $price): Plan
    {
        return $this->accepted($this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money($price, 'USD'),
            term: PlanTerm::Monthly,
            peopleCovered: 1,
            gracePeriodSeconds: 14 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        )));
    }

    /**
     * What a service answered, where it must not refuse.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $result  The answer.
     * @return TAnswer
     */
    private function accepted(object $result): object
    {
        $this->assertNotInstanceOf(Refusal::class, $result, $result instanceof Refusal ? $result->devMessage : '');

        return $result;
    }
}
