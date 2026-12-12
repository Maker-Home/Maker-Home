<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hours\SetHoursRequest;
use App\Models\Areas\Area;
use App\Models\Memberships\Plan;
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
 * stopped. A plan's areas and hours are fields of the plan, which making it and changing it take: nothing set is
 * every area and every hour; each is set whole and read back, `[]` clears it, and each left out is unchanged; each
 * refusal names its field and changes nothing, the plan's other fields sent beside it included; the areas or the
 * hours sent alone are taken by a plan whose stored facts would be refused if sent again; a change moves the
 * record's tag and a stale tag is refused; the public read of a plan joined online gives what it grants; an area's
 * read gives the hours of each area above it, the nearest first; an area granted and retired later stays named;
 * each is in the audit trail as lines of its own and announces nothing; who may set them is who may change a
 * plan, and a key holding the permission sets each; and the list of plans costs the same statements for two plans
 * as for eight.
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

    public function test_a_plan_is_made_with_its_areas_and_hours(): void
    {
        [, $as] = $this->admin();
        $wood = $this->area('Glass room');
        $made = $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Plan made limited'), 'areaIds' => [$wood->public_id], 'hours' => self::WEEKDAYS], $as)->assertStatus(201);

        $this->assertSame([['id' => $wood->public_id, 'name' => 'Glass room']], self::withoutTags($made->json('areas')));
        $this->assertSame(self::WEEKDAYS, $made->json('hours'));
        $read = $this->callOperation('GET', '/api/v1/plans/'.$made->json('id'), headers: $as)->assertStatus(200);
        $this->assertSame([[['id' => $wood->public_id, 'name' => 'Glass room']], self::WEEKDAYS], [self::withoutTags($read->json('areas')), $read->json('hours')]);
    }

    public function test_a_plan_whose_areas_or_hours_are_refused_is_not_made(): void
    {
        [, $as] = $this->admin();
        $area = $this->area('Laser room');
        $before = DB::table('plans')->count();

        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Refused areas'), 'areaIds' => [$area->public_id, $this->unknownId()->value]], $as)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['areaIds.1']]]);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Refused hours'), 'areaIds' => [$area->public_id], 'hours' => [['dayOfWeek' => 'monday', 'opens' => '17:00', 'closes' => '09:00']]], $as)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['hours.0.closes']]]);

        $this->assertSame($before, DB::table('plans')->count());
        $this->assertSame(0, DB::table('plan_areas')->where('area_id', $area->id)->count());
    }

    public function test_each_is_set_whole_the_read_gives_it_back_an_empty_list_clears_and_one_left_out_is_unchanged(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $wood = $this->area('Glass room');
        $metal = $this->area('Clay room');
        $path = '/api/v1/plans/'.$plan->public_id;

        $set = $this->callOperationFromRead('PATCH', $path, ['areaIds' => [$wood->public_id, $metal->public_id]], $as)->assertStatus(200);
        $this->assertSame([['id' => $metal->public_id, 'name' => 'Clay room'], ['id' => $wood->public_id, 'name' => 'Glass room']], self::withoutTags($set->json('areas')), 'The areas are named, by name.');
        $this->assertSame([['id' => $wood->public_id, 'name' => 'Glass room']], self::withoutTags($this->callOperationFromRead('PATCH', $path, ['areaIds' => [$wood->public_id]], $as)->assertStatus(200)->json('areas')));
        $hours = [['dayOfWeek' => 'tuesday', 'opens' => '09:00', 'closes' => '12:00'], ['dayOfWeek' => 'monday', 'opens' => '18:00', 'closes' => '24:00'], ['dayOfWeek' => 'tuesday', 'opens' => '12:00', 'closes' => '17:00']];
        $this->callOperationFromRead('PATCH', $path, ['hours' => $hours], $as)->assertStatus(200);
        $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $this->assertSame([['id' => $wood->public_id, 'name' => 'Glass room']], self::withoutTags($read->json('areas')), 'The hours sent alone leave the areas.');
        $this->assertSame([$hours[1], $hours[0], $hours[2]], $read->json('hours'), 'The week from Monday, then by the time each opens; two periods may touch.');
        $renamed = $this->callOperationFromRead('PATCH', $path, ['name' => 'Renamed plan'], $as)->assertStatus(200);
        $this->assertSame([[['id' => $wood->public_id, 'name' => 'Glass room']], [$hours[1], $hours[0], $hours[2]]], [self::withoutTags($renamed->json('areas')), $renamed->json('hours')], 'A change that sends neither leaves both.');

        $areaPath = '/api/v1/areas/'.$wood->public_id;
        $this->callOperationFromRead('PUT', $areaPath.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200)->assertJsonPath('hours', self::WEEKDAYS);
        $this->assertSame(self::WEEKDAYS, $this->callOperation('GET', $areaPath, headers: $as)->assertStatus(200)->json('hours'));

        $cleared = $this->callOperationFromRead('PATCH', $path, ['areaIds' => [], 'hours' => []], $as)->assertStatus(200);
        $this->assertSame([[], []], [$cleared->json('areas'), $cleared->json('hours')]);
        $this->callOperationFromRead('PUT', $areaPath.'/hours', ['hours' => []], $as)->assertStatus(200)->assertJsonPath('hours', []);
        $this->assertSame([0, 0, 0], [DB::table('plan_areas')->where('plan_id', $plan->id)->count(), DB::table('plan_hours')->where('plan_id', $plan->id)->count(), DB::table('area_hours')->where('area_id', $wood->id)->count()]);
    }

    public function test_each_refusal_names_the_field_and_changes_nothing_the_plans_other_fields_included(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Laser room');
        $granted = $this->area('Granted room');
        $retired = $this->area('Old room');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Areas::class)->retire($retired));
        $path = '/api/v1/plans/'.$plan->public_id;
        $this->callOperationFromRead('PATCH', $path, ['areaIds' => [$granted->public_id], 'hours' => self::WEEKDAYS], $as)->assertStatus(200);
        $name = $plan->name;

        $refusals = [
            [['hours' => [['dayOfWeek' => 'monday', 'opens' => '9:00', 'closes' => '17:00']]], 'invalidArgument', 'hours.0.opens'],
            [['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '24:01']]], 'invalidArgument', 'hours.0.closes'],
            [['hours' => [['dayOfWeek' => 'monday', 'opens' => '24:00', 'closes' => '24:00']]], 'invalidArgument', 'hours.0.opens'],
            [['hours' => [['dayOfWeek' => 'monday', 'opens' => '17:00', 'closes' => '09:00']]], 'invalidArgument', 'hours.0.closes'],
            [['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '12:01'], ['dayOfWeek' => 'monday', 'opens' => '12:00', 'closes' => '17:00']]], 'invalidArgument', 'hours.1.opens'],
            [['hours' => array_fill(0, 22, ['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '10:00'])], 'invalidArgument', 'hours'],
            [['hours' => null], 'invalidArgument', 'hours'],
            [['areaIds' => array_fill(0, 26, $area->public_id)], 'invalidArgument', 'areaIds'],
            [['areaIds' => [$area->public_id, $area->public_id]], 'invalidArgument', 'areaIds.1'],
            [['areaIds' => [$area->public_id, $this->unknownId()->value]], 'unknownReference', 'areaIds.1'],
            [['areaIds' => [$retired->public_id]], 'unknownReference', 'areaIds.0'],
            [['areaIds' => null], 'invalidArgument', 'areaIds'],
        ];
        foreach ($refusals as [$body, $code, $field]) {
            $refused = $this->callOperationFromRead('PATCH', $path, ['name' => 'Not taken', 'description' => 'Not taken.', 'areaIds' => [$area->public_id], 'hours' => [], ...$body], $as)->assertJsonPath('error.code', $code);
            $this->assertArrayHasKey($field, (array) $refused->json('error.fields'), json_encode($body).' names '.$field);
        }
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$retired->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $this->assertSame([$name, null, [['id' => $granted->public_id, 'name' => 'Granted room']], self::WEEKDAYS], [$read->json('name'), $read->json('description'), self::withoutTags($read->json('areas')), $read->json('hours')], 'Nothing sent beside a refused part is taken.');
        $this->assertSame(0, DB::table('area_hours')->where('area_id', $retired->id)->count());
    }

    public function test_areas_or_hours_alone_are_taken_by_a_plan_whose_stored_facts_would_be_refused_if_sent(): void
    {
        ['membership' => $family] = $this->fixture->family();
        $plan = $this->stored(Plan::class)->whereKey($family->plan_id)->firstOrFail();
        // A plan covering fewer people than the household of three a membership on it covers: a change that
        // sent this size would be refused.
        DB::transaction(static function () use ($plan): void {
            $plan->people_covered = 2;
            $plan->save();
        });
        [, $as] = $this->admin();
        $area = $this->area('Area '.$this->unknownId()->value);
        $path = '/api/v1/plans/'.$plan->public_id;

        $this->callOperationFromRead('PATCH', $path, ['peopleCovered' => 1], $as)->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->callOperationFromRead('PATCH', $path, ['areaIds' => [$area->public_id]], $as)->assertStatus(200)->assertJsonPath('areas.0.id', $area->public_id);
        $this->callOperationFromRead('PATCH', $path, ['hours' => self::WEEKDAYS], $as)->assertStatus(200)->assertJsonPath('hours', self::WEEKDAYS);

        $this->callOperationFromRead('PATCH', $path, ['peopleCovered' => 1, 'areaIds' => [], 'hours' => []], $as)->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $this->assertSame([2, $area->public_id, self::WEEKDAYS], [$read->json('peopleCovered'), $read->json('areas.0.id'), $read->json('hours')], 'A refused size takes neither the areas nor the hours sent beside it.');
    }

    public function test_a_change_moves_the_records_tag_and_one_from_a_stale_tag_is_refused(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Paint booth');
        $path = '/api/v1/plans/'.$plan->public_id;
        $stale = $this->withTagOf($path, $as);
        $staleArea = $this->withTagOf('/api/v1/areas/'.$area->public_id, $as);

        $moved = $this->callOperation('PATCH', $path, ['areaIds' => [$area->public_id]], $stale)->assertStatus(200);
        $this->assertNotSame($stale['If-Match'], $moved->headers->get('ETag'));
        $this->callOperation('PATCH', $path, ['hours' => self::WEEKDAYS], $stale)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame(0, DB::table('plan_hours')->where('plan_id', $plan->id)->count());
        $hoursMoved = $this->callOperation('PATCH', $path, ['hours' => self::WEEKDAYS], [...$as, 'If-Match' => (string) $moved->headers->get('ETag')])->assertStatus(200);
        $this->assertNotSame($moved->headers->get('ETag'), $hoursMoved->headers->get('ETag'), 'The hours move the tag too.');

        $set = $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => self::WEEKDAYS], $staleArea)->assertStatus(200);
        $this->assertNotSame($staleArea['If-Match'], $set->headers->get('ETag'), 'An area\'s hours move its tag.');
    }

    public function test_the_public_read_of_a_plan_joined_online_gives_its_areas_and_hours(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Glass room');
        $path = '/api/v1/plans/'.$plan->public_id;
        $this->callOperationFromRead('PATCH', $path, ['areaIds' => [$area->public_id], 'hours' => self::WEEKDAYS], $as)->assertStatus(200);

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
        $this->callOperationFromRead('PATCH', $path, ['areaIds' => [$area->public_id]], $as)->assertStatus(200);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Areas::class)->retire($area));

        $this->assertSame([['id' => $area->public_id, 'name' => 'Darkroom']], self::withoutTags($this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('areas')));
        $this->callOperationFromRead('PATCH', $path, ['areaIds' => [$area->public_id]], $as)->assertStatus(200)->assertJsonPath('areas.0.id', $area->public_id);
    }

    public function test_each_is_in_the_audit_trail_as_lines_of_its_own_and_announces_nothing(): void
    {
        [$admin, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $area = $this->area('Kiln room');
        $entries = static fn (string $type, string $operation, string $action = 'created'): int => DB::table('audit_entries')->where('record_type', $type)->where('operation_id', $operation)->where('actor_person_id', $admin->public_id)->where('action', $action)->count();
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['name' => 'Kiln plan', 'areaIds' => [$area->public_id], 'hours' => self::WEEKDAYS], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => self::WEEKDAYS], $as)->assertStatus(200);
        $this->assertSame([1, 1, 2, 2], [$entries('plan', 'changePlan', 'updated'), $entries('planArea', 'changePlan'), $entries('planHoursPeriod', 'changePlan'), $entries('areaHoursPeriod', 'setAreaHours')]);

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['areaIds' => [$area->public_id], 'hours' => self::WEEKDAYS], $as)->assertStatus(200);
        $this->assertSame([1, 1, 2], [$entries('plan', 'changePlan', 'updated'), $entries('planArea', 'changePlan'), $entries('planHoursPeriod', 'changePlan')], 'The same areas and hours write nothing.');
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['areaIds' => []], $as)->assertStatus(200);
        $this->assertSame([1, 1], [$entries('plan', 'changePlan', 'updated'), $entries('planArea', 'changePlan', 'deleted')], 'The areas alone write the areas\' lines alone.');

        $made = $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Made with limits'), 'areaIds' => [$area->public_id], 'hours' => self::WEEKDAYS], $as)->assertStatus(201);
        $this->assertSame([1, 2], [$entries('planArea', 'createPlan'), $entries('planHoursPeriod', 'createPlan')]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'plan')->where('record_public_id', $made->json('id'))->where('operation_id', 'createPlan')->where('action', 'created')->count());
        $this->assertSame([], $this->hooks->announced, 'A plan\'s areas and hours announce nothing.');
    }

    public function test_who_may_change_a_plan_sets_each_and_nobody_else(): void
    {
        $plan = $this->fixture->plan();
        $area = $this->area('Print room');
        [, $viewer] = $this->signedIn([Permission::MembersPlanView, Permission::AccessAreaView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);
        [, $planOnly] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $path = '/api/v1/plans/'.$plan->public_id;

        $this->callOperationFromRead('PATCH', $path, ['areaIds' => []], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'members.plan.edit');
        $this->callOperationFromRead('PATCH', $path, ['hours' => []], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'members.plan.edit');
        $this->callOperation('POST', '/api/v1/plans', [...$this->planBody('Not made'), 'areaIds' => [$area->public_id]], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'members.plan.create');
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => []], $planOnly)->assertStatus(403)->assertJsonPath('error.permission', 'access.area.edit');
        $this->assertSame([0, 0], [DB::table('plan_areas')->where('plan_id', $plan->id)->count(), DB::table('plan_hours')->where('plan_id', $plan->id)->count()]);

        // The permission to change a plan is the whole of it, as the two operations withdrawn asked.
        $this->callOperationFromRead('PATCH', $path, ['areaIds' => [$area->public_id], 'hours' => self::WEEKDAYS], $planOnly)->assertStatus(200)->assertJsonPath('areas.0.id', $area->public_id)->assertJsonPath('hours', self::WEEKDAYS);
    }

    public function test_a_key_holding_the_permission_sets_each(): void
    {
        $plan = $this->fixture->plan();
        $area = $this->area('Bike shop');
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, Permission::MembersPlanView, Permission::AccessAreaView]));
        // The real records of reauthentications, by which a key alone stands for one.
        $this->swap(ReauthenticationVerifier::class, $this->app->make(ReauthenticationService::class));

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['areaIds' => [$area->public_id]], $key)->assertStatus(200)->assertJsonPath('areas.0.id', $area->public_id);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['hours' => self::WEEKDAYS], $key)->assertStatus(200)->assertJsonPath('hours', self::WEEKDAYS);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area->public_id.'/hours', ['hours' => self::WEEKDAYS], $key)->assertStatus(200)->assertJsonPath('hours', self::WEEKDAYS);
        $made = $this->callOperation('POST', '/api/v1/plans', [...$this->planBody('Made by a key'), 'areaIds' => [$area->public_id], 'hours' => self::WEEKDAYS], $key)->assertStatus(201);
        $this->assertSame([$area->public_id, self::WEEKDAYS], [$made->json('areas.0.id'), $made->json('hours')]);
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
                $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['areaIds' => [$area->public_id], 'hours' => self::WEEKDAYS], $as)->assertStatus(200);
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
        return $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::MembersPlanView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, Permission::AccessAreaView]);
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
