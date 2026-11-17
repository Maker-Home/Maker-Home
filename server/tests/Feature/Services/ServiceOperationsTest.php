<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Memberships\PlanTerm;
use App\Models\Services\Service;
use App\Models\Services\ServiceTerm;
use Illuminate\Support\Facades\DB;

/**
 * The operations on extra services (docs/design.md SVC-1, SVC-3, PAY-67): listServices and readService,
 * which anyone may call, with the terms and the free units; createService and changeService under the
 * permission to manage services, each answered as it declares, refusing a field it does not declare and an
 * id it does not know, never stored along the way.
 */
final class ServiceOperationsTest extends ServicesTestCase
{
    public function test_a_service_is_made_with_its_terms_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyServiceManage]);

        $response = $this->callOperation('POST', '/api/v1/services', [
            'name' => 'Storage tote',
            'terms' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'USD']], ['term' => 'monthly', 'price' => ['amount' => 600, 'currency' => 'USD']]],
            'numbered' => true,
            'takenBy' => 'membersInGoodStanding',
            'gracePeriodSeconds' => 1209600,
        ], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'name', 'numbered', 'takenBy', 'gracePeriodSeconds', 'offered', 'terms', 'units', 'freeUnits', 'waitlistLength', 'createdAt', 'updatedAt'], array_keys((array) $response->json()), 'A service in its type\'s default tax class leaves the class out.');
        $response->assertJsonPath('name', 'Storage tote')->assertJsonPath('numbered', true)->assertJsonPath('takenBy', 'membersInGoodStanding')
            ->assertJsonPath('offered', true)->assertJsonPath('units', 0)->assertJsonPath('freeUnits', 0)
            ->assertJsonPath('terms.0.term', 'monthly')->assertJsonPath('terms.0.price', ['amount' => 600, 'currency' => 'USD'])
            ->assertJsonPath('terms.1.term', 'yearly')->assertJsonPath('terms.1.price', ['amount' => 6000, 'currency' => 'USD']);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'service')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createService'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->assertSame(2, DB::table('audit_entries')->where('record_type', 'serviceTerm')->where('operation_id', 'createService')->whereIn('record_public_id', [(string) $response->json('terms.0.id'), (string) $response->json('terms.1.id')])->count());
    }

    public function test_a_service_is_refused_a_price_in_another_currency_a_tax_class_and_a_length_twice(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyServiceManage]);
        $body = ['name' => 'Shelf', 'terms' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'USD']]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0];
        $before = DB::table('services')->count();

        $this->callOperation('POST', '/api/v1/services', [...$body, 'terms' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'EUR']]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['terms']]]);
        $this->callOperation('POST', '/api/v1/services', [...$body, 'taxClassKey' => $this->pricing->taxClass(['Sales tax' => 75000])->key], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperation('POST', '/api/v1/services', [...$body, 'terms' => [$body['terms'][0], $body['terms'][0]]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['terms']]]);
        $this->callOperation('POST', '/api/v1/services', [...$body, 'terms' => [['term' => 'yearly', 'price' => ['amount' => -1, 'currency' => 'USD']]]], $as)->assertStatus(400);
        $this->callOperation('POST', '/api/v1/services', [...$body, 'terms' => []], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['terms']]]);

        $this->assertSame($before, DB::table('services')->count());
    }

    public function test_an_undeclared_input_field_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyServiceManage]);
        $before = DB::table('services')->count();

        $this->callOperation('POST', '/api/v1/services', ['name' => 'Shelf', 'terms' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'USD']]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0, 'freeUnits' => 9], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['freeUnits']]]);
        $service = $this->services->service();
        $this->callOperation('PATCH', '/api/v1/services/'.$service->public_id, ['numbered' => false], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['numbered']]]);
        $this->callOperation('GET', '/api/v1/services/'.$service->public_id.'?detail=all')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);

        $this->assertSame($before + 1, DB::table('services')->count());
    }

    public function test_services_are_made_and_changed_only_under_their_permission_with_a_full_token(): void
    {
        $service = $this->services->service();
        [, $member] = $this->signedIn();
        [, $personal] = $this->signedIn([Permission::MoneyServiceManage], TokenScope::PersonalToken);
        $body = ['name' => 'Locker', 'terms' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'USD']]], 'numbered' => false, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 0];

        $this->callOperation('POST', '/api/v1/services', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/services', $body, $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/services', $body, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('PATCH', '/api/v1/services/'.$service->public_id, ['name' => 'Taken over'], $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, DB::table('services')->where('name', 'Locker')->count());
        $this->assertSame($service->name, $this->stored(Service::class)->whereKey($service->id)->value('name'));
    }

    public function test_anyone_reads_the_services_with_their_terms_and_free_units_and_nothing_is_stored(): void
    {
        $service = $this->services->service(monthly: 600);
        $this->services->unit($service);
        $held = $this->services->unit($service);
        $this->occupancy->hold($held);
        $plain = $this->services->service(numbered: false);
        [, $member] = $this->signedIn();

        $read = $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->assertStatus(200);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $read->assertJsonPath('units', 2)->assertJsonPath('freeUnits', 1)->assertJsonPath('terms.0.term', 'monthly')->assertJsonPath('terms.0.offered', true);
        $this->callOperation('GET', '/api/v1/services/'.$plain->public_id, headers: $member)->assertStatus(200)->assertJsonPath('units', null)->assertJsonPath('freeUnits', null);

        $page = $this->callOperation('GET', '/api/v1/services?limit=200')->assertStatus(200);
        $this->assertSame(['items', 'nextCursor'], array_keys((array) $page->json()));
        $ids = collect((array) $page->json('items'))->pluck('id')->all();
        $this->assertLessThan(array_search($plain->public_id, $ids, true), array_search($service->public_id, $ids, true));
        $this->callOperation('GET', '/api/v1/services?cursor=madeUp')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_a_caller_who_may_not_manage_services_reads_only_what_is_offered_and_no_tax_class(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $offered = $this->services->service(monthly: 600, taxClassKey: $class->key);
        $monthly = $this->services->term($offered, PlanTerm::Monthly);
        $yearly = $this->services->term($offered, PlanTerm::Yearly);
        $withdrawn = $this->services->service(taxClassKey: $class->key);
        [, $admin] = $this->signedIn([Permission::MoneyServiceManage]);
        $this->callOperation('PATCH', '/api/v1/services/'.$offered->public_id, ['terms' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'USD']]]], $admin)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/services/'.$withdrawn->public_id, ['offered' => false], $admin)->assertStatus(200);
        [, $member] = $this->signedIn();
        $notFound = (string) $this->callOperation('GET', '/api/v1/services/'.$this->unknownId()->value)->assertStatus(404)->getContent();

        foreach ([[], $member] as $as) {
            $read = $this->callOperation('GET', '/api/v1/services/'.$offered->public_id, headers: $as)->assertStatus(200);
            $this->assertArrayNotHasKey('taxClassKey', (array) $read->json());
            $this->assertSame([$yearly->public_id], collect((array) $read->json('terms'))->pluck('id')->all());
            $this->assertSame($notFound, $this->callOperation('GET', '/api/v1/services/'.$withdrawn->public_id, headers: $as)->assertStatus(404)->getContent());
            $items = collect((array) $this->callOperation('GET', '/api/v1/services?limit=200', headers: $as)->assertStatus(200)->json('items'));
            $this->assertNotContains($withdrawn->public_id, $items->pluck('id')->all());
            $listed = $items->firstWhere('id', $offered->public_id);
            $this->assertIsArray($listed);
            $this->assertArrayNotHasKey('taxClassKey', $listed);
            $this->assertSame([$yearly->public_id], collect((array) $listed['terms'])->pluck('id')->all());
        }

        $whole = $this->callOperation('GET', '/api/v1/services/'.$offered->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('taxClassKey', $class->key);
        $this->assertSame([$monthly->public_id, $yearly->public_id], collect((array) $whole->json('terms'))->pluck('id')->all());
        $this->callOperation('GET', '/api/v1/services/'.$withdrawn->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('offered', false);
        $this->assertContains($withdrawn->public_id, collect((array) $this->callOperation('GET', '/api/v1/services?limit=200', headers: $admin)->json('items'))->pluck('id')->all());
    }

    public function test_an_unknown_service_is_not_found_to_anyone(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyServiceManage]);

        $unknown = $this->callOperation('GET', '/api/v1/services/'.$this->unknownId()->value)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/services/notAnId')->assertStatus(404)->getContent());
        $this->callOperation('PATCH', '/api/v1/services/'.$this->unknownId()->value, ['name' => 'Gone'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_change_sets_what_is_sent_takes_off_a_length_left_out_and_keeps_its_row(): void
    {
        $service = $this->services->service(monthly: 600);
        $monthly = $this->services->term($service, PlanTerm::Monthly);
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        [, $as] = $this->signedIn([Permission::MoneyServiceManage]);
        $path = '/api/v1/services/'.$service->public_id;
        $this->callOperation('PATCH', $path, ['taxClassKey' => $class->key], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);

        $this->callOperation('PATCH', $path, ['terms' => [['term' => 'yearly', 'price' => ['amount' => 6500, 'currency' => 'USD']]], 'takenBy' => 'adminsAssign', 'offered' => false], $as)->assertStatus(200)
            ->assertJsonPath('terms.0.id', $monthly->public_id)->assertJsonPath('terms.0.offered', false)->assertJsonPath('terms.0.price.amount', 600)
            ->assertJsonPath('terms.1.price.amount', 6500)->assertJsonPath('terms.1.offered', true)
            ->assertJsonPath('takenBy', 'adminsAssign')->assertJsonPath('taxClassKey', null)->assertJsonPath('offered', false)->assertJsonPath('numbered', true);
        $this->callOperation('PATCH', $path, ['terms' => [['term' => 'monthly', 'price' => ['amount' => 700, 'currency' => 'USD']]]], $as)->assertStatus(200)
            ->assertJsonPath('terms.0.id', $monthly->public_id)->assertJsonPath('terms.0.offered', true)->assertJsonPath('terms.0.price.amount', 700)
            ->assertJsonPath('terms.1.offered', false);
        $this->callOperation('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', $path, ['name' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);

        $this->assertSame(2, $this->stored(ServiceTerm::class)->where('service_id', $service->id)->count());
        $entries = $this->auditEntries();
        $this->callOperation('PATCH', $path, ['name' => $service->name], $as)->assertStatus(200);
        $this->assertSame($entries, $this->auditEntries(), 'A change that changes nothing writes nothing.');
    }
}
