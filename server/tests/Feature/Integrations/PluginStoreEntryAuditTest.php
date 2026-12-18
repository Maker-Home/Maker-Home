<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Services\Integrations\PluginStores;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A value a plugin keeps in its own store, in the audit trail (docs/design.md AUD-7, INT-6): every change of
 * it carries its key, unchanged as it is, and the trail's list names its row by its plugin and its key.
 */
final class PluginStoreEntryAuditTest extends IntegrationsTestCase
{
    public function test_an_update_of_a_kept_value_writes_its_key_into_the_entry_unchanged(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $store = $this->app->make(PluginStores::class)->for((int) $plugin->recordId);

        $this->acting(static function () use ($store): void {
            $store->put('pageSize', 25);
        });
        $this->acting(static function () use ($store): void {
            $store->put('pageSize', 12);
        });
        $id = (string) DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->where('key', 'pageSize')->value('public_id');
        $update = DB::table('audit_entries')->where('record_public_id', $id)->orderByDesc('sequence')->first();

        $this->assertNotNull($update);
        /** @var list<array{field: string, before?: mixed, after?: mixed}> $changes */
        $changes = json_decode((string) $update->changes, true, 8, JSON_THROW_ON_ERROR);
        $byField = array_column($changes, null, 'field');
        $this->assertArrayHasKey('key', $byField, 'The entry names the key it is about.');
        $this->assertSame($byField['key']['before'] ?? null, $byField['key']['after'] ?? null, 'The key is written unchanged.');
        $this->assertSame('pageSize', $byField['key']['after'] ?? null);
        $this->assertArrayHasKey('value', $byField);
    }

    public function test_the_trails_list_names_a_kept_value_by_its_plugin_and_its_key(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $store = $this->app->make(PluginStores::class)->for((int) $plugin->recordId);
        $this->acting(static function () use ($store): void {
            $store->put('pageSize', 25);
        });
        $id = (string) DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->where('key', 'pageSize')->value('public_id');
        [, $as] = $this->person([Permission::SystemAuditEntryView]);

        $items = (array) $this->callOperation('GET', '/api/v1/auditEntries?recordType=pluginStoreEntry&recordId='.$id, headers: $as)->assertStatus(200)->json('items');

        $this->assertNotSame([], $items);
        $this->assertSame($plugin->name().': pageSize', $items[0]['record']['name'] ?? null);
    }

    /**
     * Run writes as a person, in one transaction, as the audit path asks.
     *
     * @param  \Closure(): void  $write  The writes.
     */
    private function acting(\Closure $write): void
    {
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($write): void {
            DB::transaction($write);
        });
    }
}
