<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Services\ServiceHolding;
use App\Models\Services\UnitRelease;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A holding of an extra service from its take to its unit found empty (docs/design.md SVC-4, SVC-8,
 * SVC-12): its member ends it and it runs to the end of what is paid; it is in grace and then expires,
 * derived from the clock, which the tests move; its unit stays held after it ends until an admin confirms
 * it empty, which is refused while it runs; readServiceUnit names the holder only to a caller who may see
 * them; and the reads, the list and the ending answer another person's holding as not found.
 */
final class ServiceHoldingLifecycleTest extends ServiceHoldingsTestCase
{
    public function test_an_ended_holding_keeps_its_unit_until_it_is_confirmed_empty(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $service = $this->services->service();
        $unit = $this->services->unit($service);
        $holding = $this->holdings->given($member, $this->yearly($service), $this->people->person());
        [, $admin] = $this->signedIn([Permission::MembersServiceUnitManage, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $releases = '/api/v1/serviceUnits/'.$unit->public_id.'/releases';

        $ended = $this->callOperation('PUT', '/api/v1/serviceHoldings/'.$holding->public_id.'/ending', null, $as)->assertStatus(200)->assertJsonPath('state', 'active')->assertJsonPath('nextDueOn', null);
        $this->assertNotNull($ended->json('endingAskedAt'));
        $this->callOperation('PUT', '/api/v1/serviceHoldings/'.$holding->public_id.'/ending', null, $as)->assertStatus(200)->assertJsonPath('endingAskedAt', $ended->json('endingAskedAt'));
        $this->callOperation('POST', $releases, null, $admin)->assertStatus(409)->assertJsonPath('error.code', 'holdingStillRuns');

        $this->travelTo(now()->addYears(2));
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn([Permission::MembersServiceUnitManage, Permission::MembersPersonView, Permission::MembersMembershipView]);

        $this->callOperation('GET', '/api/v1/serviceHoldings/'.$holding->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'ended');
        $this->callOperation('GET', '/api/v1/serviceUnits/'.$unit->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('unit.held', true)->assertJsonPath('holding.id', $holding->public_id)->assertJsonPath('paid', false);
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->json('freeUnits'), 'An ended holding keeps its unit until it is found empty.');

        $this->callOperation('POST', $releases, null, $admin)->assertStatus(200)->assertJsonPath('holding', null)->assertJsonPath('unit.held', false);

        $release = $this->stored(UnitRelease::class)->where('service_holding_id', $holding->id)->sole();
        $this->assertSame($unit->id, $release->service_unit_id);
        $this->assertSame(1, $this->hooksOfHolding('service.ended', $holding->public_id));
        $this->assertSame(1, $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->json('freeUnits'));
        $this->callOperation('POST', $releases, null, $admin)->assertStatus(409)->assertJsonPath('error.code', 'unitNotHeld');
        $this->freshKeyForEachWrite = false;
        $this->callOperation('POST', $releases, null, $admin)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
    }

    public function test_a_holding_is_in_grace_and_then_expired_with_its_unit_still_held(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $service = $this->services->service();
        $this->services->unit($service);
        $holding = $this->holdings->given($member, $this->yearly($service), $this->people->person());
        $paidThrough = (string) $this->callOperation('GET', '/api/v1/serviceHoldings/'.$holding->public_id, headers: $as)->json('paidThrough');

        $this->travelTo(CarbonImmutable::parse($paidThrough)->addDays(3)->setTime(12, 0));
        [, $as] = $this->signedIn(person: $member);
        $this->callOperation('GET', '/api/v1/serviceHoldings/'.$holding->public_id, headers: $as)->assertJsonPath('state', 'grace');
        $this->travelTo(CarbonImmutable::parse($paidThrough)->addDays(20)->setTime(12, 0));
        [, $as] = $this->signedIn(person: $member);
        $this->callOperation('GET', '/api/v1/serviceHoldings/'.$holding->public_id, headers: $as)->assertJsonPath('state', 'expired');
        [, $admin] = $this->signedIn([Permission::MembersServiceHoldingList, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $expired = collect((array) $this->callOperation('GET', '/api/v1/serviceHoldings?state=expired&serviceId='.$service->public_id, headers: $admin)->assertStatus(200)->json('items'));
        $this->assertSame([$holding->public_id], $expired->pluck('id')->all());
        $this->assertSame([], $this->callOperation('GET', '/api/v1/serviceHoldings?state=active&serviceId='.$service->public_id, headers: $admin)->json('items'));
        $this->callOperation('GET', '/api/v1/serviceHoldings?serviceId='.$this->unknownId()->value, headers: $admin)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('GET', '/api/v1/serviceHoldings?held=true', headers: $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['held']]]);
    }

    public function test_a_unit_names_its_holder_only_to_a_caller_who_may_see_them(): void
    {
        $member = $this->member();
        $service = $this->services->service();
        $unit = $this->services->unit($service);
        $this->holdings->given($member, $this->yearly($service), $this->people->person());
        [, $viewer] = $this->signedIn([Permission::MembersServiceUnitView, Permission::MembersPersonView, Permission::MembersMembershipView]);
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::MembersServiceUnitView, Permission::ReportsPersonalDataExport]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::MembersServiceUnitView->value, Permission::ReportsPersonalDataExport->value]], $admin)
            ->assertStatus(201)->json('key');

        $this->callOperation('GET', '/api/v1/serviceUnits/'.$unit->public_id, headers: $viewer)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('holding.holder.id', $member->public_id)->assertJsonPath('holding.holder.name', $member->name)->assertJsonPath('paid', true);
        $this->callOperation('GET', '/api/v1/serviceUnits/'.$unit->public_id, headers: ['MH-Integration-Key' => (string) $key])->assertStatus(200)
            ->assertJsonPath('holding', null)->assertJsonPath('unit.held', true);
        $this->callOperation('GET', '/api/v1/serviceUnits/'.$this->unknownId()->value, headers: $viewer)->assertStatus(404);
    }

    public function test_another_person_s_holdings_are_not_found_and_a_member_reads_their_own_with_a_personal_token(): void
    {
        $member = $this->member();
        $service = $this->services->service(numbered: false);
        $holding = $this->holdings->given($member, $this->yearly($service), $this->people->person());
        [, $other] = $this->signedIn();
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $member);
        $entries = $this->auditEntries();

        $notFound = $this->callOperation('GET', '/api/v1/serviceHoldings/'.$holding->public_id, headers: $other)->assertStatus(404);
        $this->assertSame($notFound->getContent(), $this->callOperation('GET', '/api/v1/serviceHoldings/'.$this->unknownId()->value, headers: $other)->assertStatus(404)->getContent());
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/serviceHoldings', headers: $other)->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/serviceHoldings/'.$holding->public_id.'/ending', null, $other)->assertStatus(404);
        $this->assertNull($this->stored(ServiceHolding::class)->whereKey($holding->id)->value('ending_asked_at'));

        $this->callOperation('GET', '/api/v1/serviceHoldings/'.$holding->public_id, headers: $personal)->assertStatus(200)->assertJsonPath('holder.id', $member->public_id);
        $list = $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/serviceHoldings', headers: $personal)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$holding->public_id], collect((array) $list->json('items'))->pluck('id')->all());
        $this->assertSame(['items', 'nextCursor'], array_keys((array) $list->json()));
        $this->callOperation('PUT', '/api/v1/serviceHoldings/'.$holding->public_id.'/ending', null, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertSame($entries, $this->auditEntries(), 'Reading stores nothing.');
        $this->assertSame(0, DB::table('unit_releases')->where('service_holding_id', $holding->id)->count());
    }
}
