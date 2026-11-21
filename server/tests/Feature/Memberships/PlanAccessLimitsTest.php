<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hours\SetHoursRequest;
use App\Http\Requests\Memberships\SetPlanAreasRequest;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Services\Areas\Areas;
use App\Services\SignIn\ReauthenticationService;
use App\Support\Refusal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The areas a plan grants, a plan's hours and an area's hours (docs/design.md MEM-3, ACC-16, API-26), the clock
 * stopped: nothing set is every area and every hour; each is set whole and read back, `[]` clears it, each
 * refusal of a set is given once, a set moves the record's tag and a stale tag is refused; the public read of a
 * plan joined online gives what it grants; an area's read gives the hours of each area above it, the nearest
 * first; an area granted and retired later stays named; a set is in the audit trail; a key holding the
 * permission sets each; and the list of plans costs the same statements for two plans as for eight.
 */
final class PlanAccessLimitsTest extends MembershipsTestCase
{
    /** A week's weekday daytime, as sent. */
    private const array WEEKDAYS = [
        ['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '17:00'],
        ['dayOfWeek' => 'tuesday', 'opens' => '09:00', 'closes' => '17:00'],
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    /**
     * Call an operation, forgetting this test's form requests after it.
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
        $this->app->forgetInstance(SetHoursRequest::class);
        $this->app->forgetInstance(SetPlanAreasRequest::class);

        return $response;
    }

    public function test_a_plan_and_an_area_start_with_no_limit(): void
    {
        [, $as] = $this->admin();
        $plan = $this->callOperationFromRead('POST', '/api/v1/plans', $this->planBody('Plan with no limit'), $as)->assertStatus(201);
        $this->assertSame([[], []], [$plan->json('areas'), $plan->json('hours')], 'A new plan grants every area at every hour.');
        $area = $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->unknownId()->value, 'parentId' => null], $as)->assertStatus(201);
        $this->assertSame([[], []], [$area->json('hours'), $area->json('hoursAbove')], 'A new area is open at every hour.');
        $read = $this->callOperation('GET', '/api/v1/areas/'.$area->json('id'), headers: $as)->assertStatus(200);
        $this->assertSame([[], []], [$read->json('hours'), $read->json('hoursAbove')]);
    }

    public function test_each_setter_sets_whole_the_read_gives_it_back_and_an_empty_list_clears(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $wood = $this->area('Glass room');
        $metal = $this->area('Clay room');
        $path = '/api/v1/plans/'.$plan->public_id;

        $set = $this->callOperationFromRead('PUT', $path.'/areas', ['areaIds' => [$wood->public_id, $metal->public_id]], $as)->assertStatus(200);
        $this->assertSame([['id' => $metal->public_id, 'name' => 'Clay room'], ['id' => $wood->public_id, 'name' => 'Glass room']], self::withoutTags($set->json('areas')), 'The areas are named, by name.');
        $this->assertSame([['id' => $wood->public_id, 'name' => 'Glass room']], self::withoutTags($this->callOperationFromRead('PUT', $path.'/areas', ['areaIds' => [$wood->public_id]], $as)->assertStatus(200)->json('areas')));
        $hours = [['dayOfWeek' => 'tuesday', 'opens' => '09:00', 'closes' => '12:00'], ['dayOfWeek' => 'monday', 'opens' => '18:00', 'closes' => '24:00'], ['dayOfWeek' => 'tuesday', 'opens' => '12:00', 'closes' => '17:00']];
        $this->callOperationFromRead('PUT', $path.'/hours', ['hours' => $hours], $as)->assertStatus(200);
        $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $this->assertSame([['id' => $wood->public_id, 'name' => 'Glass room']], self::withoutTags($read->json('areas')));
        $this->assertSame([$hours[1], $hours[0], $hours[2]], $read->json('hours'), 'The week from Monday, then by the time each opens; two periods may touch.');

        $areaPath = '/api/v1/areas/'.$wood->public_id;
        $this->callOperationFromRead('PUT', $areaPath.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200)->assertJsonPath('hours', self::WEEKDAYS);
        $this->assertSame(self::WEEKDAYS, $this->callOperation('GET', $areaPath, headers: $as)->assertStatus(200)->json('hours'));

        $this->callOperationFromRead('PUT', $path.'/areas', ['areaIds' => []], $as)->assertStatus(200)->assertJsonPath('areas', []);
        $this->callOperationFromRead('PUT', $path.'/hours', ['hours' => []], $as)->assertStatus(200)->assertJsonPath('hours', []);
        $this->callOperationFromRead('PUT', $areaPath.'/hours', ['hours' => []], $as)->assertStatus(200)->assertJsonPath('hours', []);
        $this->assertSame([0, 0, 0], [DB::table('plan_areas')->where('plan_id', $plan->id)->count(), DB::table('plan_hours')->where('plan_id', $plan->id)->count(), DB::table('area_hours')->where('area_id', $wood->id)->count()]);
    }

    public function test_each_refusal_of_a_set_names_the_field_and_sets_nothing(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Laser room');
        $retired = $this->area('Old room');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Areas::class)->retire($retired));
        $path = '/api/v1/plans/'.$plan->public_id;

        $refusals = [
            [$path.'/hours', ['hours' => [['dayOfWeek' => 'monday', 'opens' => '9:00', 'closes' => '17:00']]], 'malformed', 'hours.0.opens'],
            [$path.'/hours', ['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '24:01']]], 'malformed', 'hours.0.closes'],
            [$path.'/hours', ['hours' => [['dayOfWeek' => 'monday', 'opens' => '24:00', 'closes' => '24:00']]], 'malformed', 'hours.0.opens'],
            [$path.'/hours', ['hours' => [['dayOfWeek' => 'monday', 'opens' => '17:00', 'closes' => '09:00']]], 'malformed', 'hours.0.closes'],
            [$path.'/hours', ['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '12:01'], ['dayOfWeek' => 'monday', 'opens' => '12:00', 'closes' => '17:00']]], 'malformed', 'hours.1.opens'],
            [$path.'/hours', ['hours' => array_fill(0, 22, ['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '10:00'])], 'malformed', 'hours'],
            [$path.'/areas', ['areaIds' => array_fill(0, 26, $area->public_id)], 'malformed', 'areaIds'],
            [$path.'/areas', ['areaIds' => [$area->public_id, $area->public_id]], 'malformed', 'areaIds.1'],
            [$path.'/areas', ['areaIds' => [$area->public_id, $this->unknownId()->value]], 'unknownReference', 'areaIds.1'],
            [$path.'/areas', ['areaIds' => [$retired->public_id]], 'unknownReference', 'areaIds.0'],
        ];
        foreach ($refusals as [$uri, $body, $code, $field]) {
            $refused = $this->callOperationFromRead('PUT', $uri, $body, $as)->assertJsonPath('error.code', $code);
            $this->assertArrayHasKey($field, (array) $refused->json('error.fields'), $uri.' names '.$field);
        }
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$retired->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame([0, 0, 0], [DB::table('plan_areas')->where('plan_id', $plan->id)->count(), DB::table('plan_hours')->where('plan_id', $plan->id)->count(), DB::table('area_hours')->where('area_id', $retired->id)->count()]);
    }

    public function test_a_set_moves_the_records_tag_and_one_from_a_stale_tag_is_refused(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Paint booth');
        $path = '/api/v1/plans/'.$plan->public_id;
        $stale = $this->withTagOf($path, $as);
        $staleArea = $this->withTagOf('/api/v1/areas/'.$area->public_id, $as);

        $moved = $this->callOperation('PUT', $path.'/areas', ['areaIds' => [$area->public_id]], $stale)->assertStatus(200);
        $this->assertNotSame($stale['If-Match'], $moved->headers->get('ETag'));
        $this->callOperation('PUT', $path.'/hours', ['hours' => self::WEEKDAYS], $stale)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame(0, DB::table('plan_hours')->where('plan_id', $plan->id)->count());
        $this->callOperation('PUT', $path.'/hours', ['hours' => self::WEEKDAYS], [...$as, 'If-Match' => (string) $moved->headers->get('ETag')])->assertStatus(200);

        $set = $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => self::WEEKDAYS], $staleArea)->assertStatus(200);
        $this->assertNotSame($staleArea['If-Match'], $set->headers->get('ETag'), 'An area\'s hours move its tag.');
    }

    public function test_the_public_read_of_a_plan_joined_online_gives_its_areas_and_hours(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Glass room');
        $path = '/api/v1/plans/'.$plan->public_id;
        $this->callOperationFromRead('PUT', $path.'/areas', ['areaIds' => [$area->public_id]], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', $path.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200);

        $public = $this->callOperation('GET', $path)->assertStatus(200);
        $this->assertSame([[['id' => $area->public_id, 'name' => 'Glass room']], self::WEEKDAYS], [self::withoutTags($public->json('areas')), $public->json('hours')]);
        $row = null;
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/plans?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $row = $item['id'] === $plan->public_id ? $item : $row;
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $this->assertSame(self::WEEKDAYS, $row['hours'] ?? null, 'A row of the list gives them too.');
    }

    public function test_an_areas_read_gives_the_hours_of_each_area_above_it_that_has_some_the_nearest_first(): void
    {
        [, $as] = $this->admin();
        $site = $this->area('Site');
        $building = $this->area('Building', $site);
        $floor = $this->area('Floor', $building);
        $room = $this->area('Room', $floor);
        $siteHours = [['dayOfWeek' => 'sunday', 'opens' => '00:00', 'closes' => '24:00']];
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$site->public_id.'/hours', ['hours' => $siteHours], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$floor->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/areas/'.$room->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([], $read->json('hours'));
        $this->assertSame([
            ['area' => ['id' => $floor->public_id, 'name' => 'Floor'], 'hours' => self::WEEKDAYS],
            ['area' => ['id' => $site->public_id, 'name' => 'Site'], 'hours' => $siteHours],
        ], self::withoutTags($read->json('hoursAbove')));
    }

    public function test_an_area_granted_and_retired_later_stays_named_and_may_be_sent_again(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Darkroom');
        $path = '/api/v1/plans/'.$plan->public_id;
        $this->callOperationFromRead('PUT', $path.'/areas', ['areaIds' => [$area->public_id]], $as)->assertStatus(200);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Areas::class)->retire($area));

        $this->assertSame([['id' => $area->public_id, 'name' => 'Darkroom']], self::withoutTags($this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('areas')));
        $this->callOperationFromRead('PUT', $path.'/areas', ['areaIds' => [$area->public_id]], $as)->assertStatus(200)->assertJsonPath('areas.0.id', $area->public_id);
    }

    public function test_a_set_is_in_the_audit_trail_with_its_actor(): void
    {
        [$admin, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Kiln room');
        $entries = static fn (string $type, string $operation): int => DB::table('audit_entries')->where('record_type', $type)->where('operation_id', $operation)->where('actor_person_id', $admin->public_id)->where('action', 'created')->count();

        $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/areas', ['areaIds' => [$area->public_id]], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200);

        $this->assertSame([1, 2, 2], [$entries('planArea', 'setPlanAreas'), $entries('planHoursPeriod', 'setPlanHours'), $entries('areaHoursPeriod', 'setAreaHours')]);
        $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200);
        $this->assertSame(2, $entries('planHoursPeriod', 'setPlanHours'), 'The same hours write nothing.');
    }

    public function test_a_caller_without_the_permission_is_refused_each(): void
    {
        $plan = $this->fixture->plan();
        $area = $this->area('Print room');
        [, $viewer] = $this->signedIn([Permission::MembersPlanView, Permission::AccessAreaView]);

        $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/areas', ['areaIds' => []], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'money.plan.manage');
        $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/hours', ['hours' => []], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'money.plan.manage');
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => []], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'access.area.manage');
    }

    public function test_a_key_holding_the_permission_sets_each(): void
    {
        $plan = $this->fixture->plan();
        $area = $this->area('Bike shop');
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MoneyPlanManage, Permission::AccessAreaManage, Permission::MembersPlanView, Permission::AccessAreaView]));
        // The real records of reauthentications, by which a key alone stands for one.
        $this->app->instance(ReauthenticationVerifier::class, $this->app->make(ReauthenticationService::class));

        $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/areas', ['areaIds' => [$area->public_id]], $key)->assertStatus(200)->assertJsonPath('areas.0.id', $area->public_id);
        $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/hours', ['hours' => self::WEEKDAYS], $key)->assertStatus(200)->assertJsonPath('hours', self::WEEKDAYS);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => self::WEEKDAYS], $key)->assertStatus(200)->assertJsonPath('hours', self::WEEKDAYS);
    }

    public function test_the_list_of_plans_costs_the_same_statements_for_two_plans_as_for_eight(): void
    {
        [, $as] = $this->admin();
        $area = $this->area('Shared shop');
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements++;
        });
        $counts = [];
        foreach ([2, 6] as $more) {
            for ($made = 0; $made < $more; $made++) {
                $plan = $this->fixture->plan();
                $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/areas', ['areaIds' => [$area->public_id]], $as)->assertStatus(200);
                $this->callOperationFromRead('PUT', '/api/v1/plans/'.$plan->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200);
            }
            $before = $statements;
            $listed = $this->callOperation('GET', '/api/v1/plans?limit=100', headers: $as)->assertStatus(200);
            $counts[] = $statements - $before;
            $this->assertGreaterThanOrEqual($more, count((array) $listed->json('items')));
        }

        $this->assertSame($counts[0], $counts[1], 'Eight plans cost no more statements than two.');
    }

    /**
     * A person who manages plans and areas everywhere and views both, signed in.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function admin(): array
    {
        return $this->signedIn([Permission::MoneyPlanManage, Permission::MembersPlanView, Permission::AccessAreaManage, Permission::AccessAreaView]);
    }

    /**
     * An area made through the areas' service.
     *
     * @param  string  $name  Its name.
     * @param  ?Area  $parent  The area it goes inside; null for the top.
     */
    private function area(string $name, ?Area $parent = null): Area
    {
        $area = $this->app->make(Areas::class)->create($name, $parent, null);
        $this->assertInstanceOf(Area::class, $area);

        return $area;
    }

    /**
     * The body of making a plan.
     *
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private function planBody(string $name): array
    {
        return ['name' => $name, 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => true];
    }
}
