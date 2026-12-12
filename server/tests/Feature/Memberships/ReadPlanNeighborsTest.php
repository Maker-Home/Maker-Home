<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Models\Memberships\Plan;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readPlanNeighbors (docs/design.md ADM-1, MEM-3, MEM-4, R581): a plan's place in the list of plans, the oldest
 * first, as listing the plans gives it to the caller. The plans on either side are those beside it on the
 * list's own pages, with its place and the list's total, each named by its name. A caller who holds
 * `members.plan.view` steps through every plan, a personal token and an integration key as a person holding it
 * does; any other caller, a visitor among them, steps through the plans joined online alone, and is refused a
 * plan that is not, naming the permission, in the words and with the count reading it gives. The call is
 * refused for an id that names no plan and for a field, since the list takes no filter. Who is given a plan is a
 * permission, so this read has its full set.
 */
final class ReadPlanNeighborsTest extends MembershipsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Every caller of one test shares the test's address, and each walks every page of a list that the run's
        // other tests fill with plans: the public reading limit is lifted so the walks, two to a page, fit.
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicReading), 100000);
    }

    public function test_the_plans_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $made = $this->madePlans(5);
        [, $as] = $this->signedIn([Permission::MembersPlanView]);

        $walked = $this->assertStepsAsListed($as, $made, 'a viewer');

        $ours = array_values(array_filter($walked, static fn (string $id): bool => in_array($id, array_map(static fn (Plan $plan): string => $plan->public_id, $made), true)));
        $this->assertSame(array_map(static fn (Plan $plan): string => $plan->public_id, $made), $ours, 'The oldest first.');
        $placed = $this->neighborsOf($made[2], $as)->assertStatus(200);
        $this->assertSame([$made[1]->name, $made[3]->name], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its name, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_each_plans_neighbors_are_the_rows_beside_it_on_every_page_of_the_list_it_is_given(): void
    {
        $made = $this->madePlans(4);
        $this->notOnline($made[1]);
        $this->notOnline($made[2]);
        $online = [$made[0], $made[3]];
        [$viewer, $asViewer] = $this->signedIn([Permission::MembersPlanView]);
        [$member, $asMember] = $this->signedIn();
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->grantPermissionsTo($lapsed['person'], [Permission::MembersPlanView]);
        $everyPlan = [
            'a role that gives the permission' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given the permission' => $this->key([Permission::MembersPlanView]),
            'a person who may change plans and view them' => $this->signedIn([Permission::MembersPlanView, Permission::MembersPlanEdit])[1],
        ];
        $onlineOnly = [
            'a visitor' => [],
            'a member without the permission' => $asMember,
            'a personal token of that member' => $this->signedInWithPersonalToken(person: $member)[1],
            'an integration key given another permission' => $this->key([Permission::MembersPlanCreate]),
            'an admin whose powers are not live' => $lapsed['headers'],
        ];

        foreach ($everyPlan as $who => $headers) {
            $walked = $this->assertStepsAsListed($headers, $made, $who);
            $this->assertSame(array_map(static fn (Plan $plan): string => $plan->public_id, $made), array_values(array_intersect($walked, array_map(static fn (Plan $plan): string => $plan->public_id, $made))), "{$who} steps through every plan.");
        }
        foreach ($onlineOnly as $who => $headers) {
            $walked = $this->assertStepsAsListed($headers, $online, $who);
            $this->assertNotContains($made[1]->public_id, $walked, "{$who} is given no plan that is not joined online.");
            $this->assertNotContains($made[2]->public_id, $walked, "{$who} is given no plan that is not joined online.");
        }
    }

    public function test_a_plan_the_caller_is_not_given_is_refused_as_reading_it_refuses_it_and_counted_the_same(): void
    {
        $plan = $this->notOnline($this->madePlans(1)[0]);
        [$member, $asMember] = $this->signedIn();
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->grantPermissionsTo($lapsed['person'], [Permission::MembersPlanView]);
        [$viewer] = $this->signedIn([Permission::MembersPlanView]);
        $callers = [
            'a visitor' => [],
            'a member without the permission' => $asMember,
            'a personal token of that member' => $this->signedInWithPersonalToken(person: $member)[1],
            'an integration key given another permission' => $this->key([Permission::MembersPlanCreate]),
            'an admin whose powers are not live' => $lapsed['headers'],
            'a personal token narrowed to reading members, of a person who holds the permission' => $this->callers->withPersonalToken($viewer, [TokenScope::MembersRead])['headers'],
        ];

        foreach ($callers as $who => $headers) {
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id, headers: $headers);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($plan, $headers);

            $this->assertSame($read->getStatusCode(), $placed->getStatusCode(), "{$who}: answered as the read answers them. ".$placed->getContent());
            if ($read->getStatusCode() === 200) {
                $this->assertSame($plan->public_id, (string) $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id, headers: $headers)->json('id'), "{$who}: given the plan.");

                continue;
            }
            $this->assertSame($read->json('error'), $placed->json('error'), "{$who}: refused as the read refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: counted as the read counts it.");
        }
        $this->neighborsOf($plan, $asMember)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersPlanView->value);
    }

    public function test_an_unknown_plan_is_not_found_and_the_read_takes_no_field(): void
    {
        $plan = $this->madePlans(1)[0];
        [, $as] = $this->signedIn([Permission::MembersPlanView]);
        $path = '/api/v1/plans/'.$plan->public_id.'/neighbors';

        foreach ([[], $as] as $headers) {
            $unknown = $this->unknownId()->value;
            $read = $this->callOperation('GET', '/api/v1/plans/'.$unknown, headers: $headers)->assertStatus(404);
            $this->assertSame($read->json('error'), $this->callOperation('GET', '/api/v1/plans/'.$unknown.'/neighbors', headers: $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound')->json('error'), 'An unknown id is answered as reading it answers it.');
        }
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'sort' => 'name'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the list from its start to its end, two to a page, so the walk crosses pages, and hold each plan given
     * to its place: the rows
     * on either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<Plan>  $plans  The plans, each one the caller is given.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $plans, string $case): array
    {
        $walked = [];
        $cursor = null;
        $pages = 0;
        do {
            $pages++;
            $page = $this->callOperation('GET', '/api/v1/plans?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/plans?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        $this->assertCount($total, $walked, "{$case}: the walk passes every plan the list counts.");
        if (count($plans) > 2) {
            $this->assertGreaterThan(1, $pages, "{$case}: the walk crosses a page of the list.");
        }
        foreach ($plans as $plan) {
            $place = array_search($plan->public_id, $walked, true);
            $this->assertIsInt($place, "{$case}: {$plan->public_id} is listed.");
            $placed = $this->neighborsOf($plan, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$plan->public_id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$plan->public_id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$plan->public_id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A plan's place.
     *
     * @param  Plan  $plan  The plan.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(Plan $plan, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id.'/neighbors', headers: $headers);
    }

    /**
     * Plans made one after another, each joined online, so the last is the newest.
     *
     * @param  int  $count  How many.
     * @return list<Plan> The oldest first.
     */
    private function madePlans(int $count): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $made[] = $this->fixture->plan();
        }

        return $made;
    }

    /**
     * A plan the public cannot buy, as the treasurer sets it.
     *
     * @param  Plan  $plan  The plan.
     */
    private function notOnline(Plan $plan): Plan
    {
        [, $treasurer] = $this->signedIn([Permission::MembersPlanView, Permission::MembersPlanEdit]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['publicCanBuy' => false], $treasurer)->assertStatus(200);

        return $plan;
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
