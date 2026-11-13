<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Memberships\Plan;
use Illuminate\Support\Facades\DB;

/**
 * The operations on plans (docs/design.md MEM-3, PRM-2, D175): createPlan and changePlan under the
 * treasurer's permission, readPlan and listPlans under the permission to view plans, each answered as it
 * declares, never stored along the way, refusing a field it does not declare and an id it does not know.
 */
final class PlanOperationsTest extends MembershipsTestCase
{
    public function test_a_plan_is_made_audited_and_answered_as_declared(): void
    {
        [$treasurer, $as] = $this->signedIn([Permission::MoneyPlanManage]);

        $response = $this->callOperation('POST', '/api/v1/plans', $this->planBody('Plan made'), $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'name', 'price', 'term', 'peopleCovered', 'gracePeriodSeconds', 'needsApproval', 'publicCanBuy', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('name', 'Plan made')->assertJsonPath('price.amount', 2500)->assertJsonPath('price.currency', 'USD')
            ->assertJsonPath('term', 'monthly')->assertJsonPath('peopleCovered', 1)->assertJsonPath('gracePeriodSeconds', 1209600)
            ->assertJsonPath('needsApproval', false)->assertJsonPath('publicCanBuy', true);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_kind', 'plan')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $treasurer->public_id, 'createPlan'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_making_a_plan_needs_the_treasurers_permission_and_a_full_scope_token(): void
    {
        [, $viewer] = $this->signedIn([Permission::MembersPlanView]);
        [, $personal] = $this->signedIn([Permission::MoneyPlanManage], TokenScope::PersonalToken);
        $before = DB::table('plans')->count();

        $this->callOperation('POST', '/api/v1/plans', $this->planBody('Refused'))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/plans', $this->planBody('Refused'), $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/plans', $this->planBody('Refused'), $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertSame($before, DB::table('plans')->count());
    }

    public function test_an_undeclared_field_a_missing_field_and_a_number_sent_as_text_are_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyPlanManage]);
        $before = DB::table('plans')->count();

        $this->callOperation('POST', '/api/v1/plans', [...$this->planBody('Extra'), 'grants' => 'door'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['grants']]]);
        $this->callOperation('POST', '/api/v1/plans', [...$this->planBody('Extra'), 'price' => ['amount' => 1, 'currency' => 'USD', 'tax' => 0]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['price.tax']]]);
        $body = $this->planBody('Missing');
        unset($body['term']);
        $this->callOperation('POST', '/api/v1/plans', $body, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['term']]]);
        $this->callOperation('POST', '/api/v1/plans', [...$this->planBody('Text'), 'peopleCovered' => '2'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleCovered']]]);
        $this->callOperation('POST', '/api/v1/plans', [...$this->planBody('Lower'), 'price' => ['amount' => 1, 'currency' => 'usd']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['price.currency']]]);
        $this->assertSame($before, DB::table('plans')->count());
    }

    public function test_a_plan_is_read_and_an_unknown_id_is_not_found(): void
    {
        $plan = $this->fixture->plan(3);
        [, $as] = $this->signedIn([Permission::MembersPlanView]);

        $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('id', $plan->public_id)->assertJsonPath('peopleCovered', 3)->assertJsonPath('name', $plan->name);
        $unknown = $this->callOperation('GET', '/api/v1/plans/'.$this->unknownId()->value, headers: $as);
        $unknown->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/plans/notAnId', headers: $as)->assertStatus(404)->getContent());
        $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id.'?detail=all', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);
    }

    public function test_a_change_changes_only_what_it_sends_and_is_audited(): void
    {
        $plan = $this->fixture->plan();
        [$treasurer, $as] = $this->signedIn([Permission::MoneyPlanManage]);

        $response = $this->callOperation('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => 3000, 'currency' => 'USD'], 'publicCanBuy' => false], $as);

        $response->assertStatus(200)->assertJsonPath('price.amount', 3000)->assertJsonPath('publicCanBuy', false)
            ->assertJsonPath('name', $plan->name)->assertJsonPath('gracePeriodSeconds', $plan->grace_period_seconds)->assertJsonPath('term', 'monthly');
        $stored = $this->stored(Plan::class)->whereKey($plan->id)->firstOrFail();
        $this->assertSame([3000, false, $plan->name], [$stored->price_amount, $stored->public_can_buy, $stored->name]);
        $entry = DB::table('audit_entries')->where('record_kind', 'plan')->where('record_public_id', $plan->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$treasurer->public_id, 'changePlan'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_change_that_sends_nothing_or_half_a_price_or_an_unknown_field_is_refused_and_an_unknown_plan_is_not_found(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MoneyPlanManage]);
        [, $viewer] = $this->signedIn([Permission::MembersPlanView]);

        $this->callOperation('PATCH', '/api/v1/plans/'.$plan->public_id, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => 10]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['price.currency']]]);
        $this->callOperation('PATCH', '/api/v1/plans/'.$plan->public_id, ['colour' => 'blue'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('PATCH', '/api/v1/plans/'.$this->unknownId()->value, ['name' => 'Gone'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PATCH', '/api/v1/plans/'.$plan->public_id, ['name' => 'Not yours'], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, DB::table('audit_entries')->where('record_kind', 'plan')->where('record_public_id', $plan->public_id)->where('action', 'updated')->count());
    }

    public function test_the_plans_are_listed_a_page_at_a_time_oldest_first(): void
    {
        $first = $this->fixture->plan();
        $second = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanView]);
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/plans?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $this->assertSame(['items', 'nextCursor'], array_keys((array) $page->json()));
            $ids = [...$ids, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $this->assertLessThan(array_search($second->public_id, $ids, true), array_search($first->public_id, $ids, true));
        $one = $this->callOperation('GET', '/api/v1/plans?limit=1', headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $one->json('items'));
        $this->assertIsString($one->json('nextCursor'));
        $this->callOperation('GET', '/api/v1/plans?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', '/api/v1/plans?name=x', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
    }

    /**
     * The body of a plan to make.
     *
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private function planBody(string $name): array
    {
        return [
            'name' => $name,
            'price' => ['amount' => 2500, 'currency' => 'USD'],
            'term' => 'monthly',
            'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600,
            'needsApproval' => false,
            'publicCanBuy' => true,
        ];
    }
}
