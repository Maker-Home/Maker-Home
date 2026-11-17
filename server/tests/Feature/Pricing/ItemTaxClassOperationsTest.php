<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Items\ItemsTestCase;

/**
 * Setting an extra item's lines apart in a tax class (docs/design.md PAY-66, PAY-67, PAY-72):
 * setItemTaxClass, the tax table's own operation for it, under the treasurer's permission with a
 * reauthentication each time and on advice where the class is taxed, which the item's row and its audit entry
 * keep. The operations that make or change an item take no tax class. Every tax is worked by hand in
 * whole minor units in a comment beside its assertion.
 */
final class ItemTaxClassOperationsTest extends ItemsTestCase
{
    public function test_an_item_is_set_apart_in_a_taxed_class_only_on_advice_which_its_row_and_audit_entry_keep(): void
    {
        $item = $this->items->item(yearly: 6000);
        $term = $this->items->term($item, PlanTerm::Yearly);
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        [$treasurer, $as] = $this->signedIn([Permission::MoneyTaxTableManage]);
        $path = "/api/v1/items/{$item->public_id}/taxClass";

        $this->callOperation('PUT', $path, ['taxClassKey' => $class->key], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['advisedBy']]]);
        $this->assertNull($this->stored(Item::class)->whereKey($item->id)->value('tax_class_key'));

        $response = $this->callOperation('PUT', $path, ['taxClassKey' => $class->key, 'advisedBy' => 'The accountant, by letter.'], $as);

        $response->assertStatus(200)->assertExactJson(['itemId' => $item->public_id, 'taxClassKey' => $class->key]);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $stored = $this->stored(Item::class)->whereKey($item->id)->sole();
        $this->assertSame([$class->key, 'The accountant, by letter.'], [$stored->tax_class_key, $stored->tax_class_advised_by]);
        $entry = DB::table('audit_entries')->where('record_type', 'item')->where('record_public_id', $item->public_id)->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$treasurer->public_id, 'setItemTaxClass'], [$entry->actor_person_id, $entry->operation_id]);
        $fields = array_column((array) json_decode((string) $entry->changes, true, 512, JSON_THROW_ON_ERROR), 'after', 'field');
        $this->assertSame([$class->key, 'The accountant, by letter.'], [$fields['taxClassKey'] ?? null, $fields['taxClassAdvisedBy'] ?? null]);
        // 7.5% of 60.00 is 4.50.
        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'itemTerm', 'thingId' => $term->public_id])
            ->assertStatus(200)->assertJsonPath('lines.0.taxes.0.amount.amount', 450)->assertJsonPath('total.amount', 6450);

        $this->callOperation('PUT', $path, ['taxClassKey' => null], $as)->assertStatus(200)->assertExactJson(['itemId' => $item->public_id, 'taxClassKey' => null]);
        $back = $this->stored(Item::class)->whereKey($item->id)->sole();
        $this->assertSame([null, null], [$back->tax_class_key, $back->tax_class_advised_by]);
    }

    public function test_a_donation_is_never_set_apart_and_its_row_is_left(): void
    {
        $donation = $this->items->donation();
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        [, $as] = $this->signedIn([Permission::MoneyTaxTableManage]);

        $this->callOperation('PUT', "/api/v1/items/{$donation->public_id}/taxClass", ['taxClassKey' => $class->key, 'advisedBy' => 'The accountant, by letter.'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);

        $this->assertSame([null, null], array_values((array) DB::table('items')->where('id', $donation->id)->first(['tax_class_key', 'tax_class_advised_by'])));
    }

    public function test_an_item_is_set_apart_only_by_the_tax_tables_managers_with_a_full_token_and_a_reauthentication_each_time(): void
    {
        $this->assertTrue(Permission::MoneyTaxTableManage->personOnly());
        $this->assertFalse(Permission::MoneyItemManage->personOnly());
        $item = $this->items->item();
        $class = $this->pricing->taxClass(taxed: false);
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::MoneyItemManage]);
        $keyBody = ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::MoneyItemManage->value]];
        $key = ['MH-Integration-Key' => (string) $this->callOperation('POST', '/api/v1/integrationKeys', $keyBody, $admin)->assertStatus(201)->json('key')];
        [, $viewer] = $this->signedIn([Permission::MoneyTaxTableView]);
        [, $personal] = $this->signedIn([Permission::MoneyTaxTableManage], TokenScope::PersonalToken);
        [, $as] = $this->signedIn([Permission::MoneyTaxTableManage]);
        $path = "/api/v1/items/{$item->public_id}/taxClass";
        $body = ['taxClassKey' => $class->key];

        $this->callOperation('PUT', $path, $body)->assertStatus(401);
        $this->callOperation('PUT', $path, $body, $key)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.taxTable.manage');
        $this->callOperation('PUT', $path, $body, $viewer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.taxTable.manage');
        $this->callOperation('PUT', $path, $body, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->reauthentications->given = false;
        $this->callOperation('PUT', $path, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertNull($this->stored(Item::class)->whereKey($item->id)->value('tax_class_key'));
    }

    public function test_an_untaxed_class_needs_no_advice_and_an_unknown_class_item_or_field_is_refused(): void
    {
        $item = $this->items->item();
        $class = $this->pricing->taxClass(taxed: false);
        [, $as] = $this->signedIn([Permission::MoneyTaxTableManage]);
        $path = "/api/v1/items/{$item->public_id}/taxClass";

        $this->callOperation('PUT', $path, ['taxClassKey' => 'noSuchClass'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperation('PUT', '/api/v1/items/'.$this->unknownId()->value.'/taxClass', ['taxClassKey' => $class->key], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PUT', $path, ['taxClassKey' => $class->key, 'advice' => 'Typed under another name.'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['advice']]]);
        $this->callOperation('PUT', $path, [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperation('PUT', $path, ['taxClassKey' => "{$class->key}\n"], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->assertNull($this->stored(Item::class)->whereKey($item->id)->value('tax_class_key'));

        $this->callOperation('PUT', $path, ['taxClassKey' => $class->key], $as)->assertStatus(200)->assertJsonPath('taxClassKey', $class->key);
        $entries = $this->auditEntries();
        $this->callOperation('PUT', $path, ['taxClassKey' => $class->key], $as)->assertStatus(200);
        $this->assertSame($entries, $this->auditEntries(), 'A setting that changes nothing writes nothing.');
    }
}
