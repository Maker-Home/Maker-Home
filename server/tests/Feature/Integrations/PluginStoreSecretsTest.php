<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\RandomSource;
use App\Services\Integrations\PluginSecrets;
use App\Services\Integrations\PluginStores;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * A secret a plugin keeps in its own store (docs/design.md INT-6, SEC-4, SEC-64, AUD-9): encrypted in a
 * column of its own, read back only as a secret, never held by the audit trail, and encrypted again when
 * the master key is replaced.
 */
final class PluginStoreSecretsTest extends IntegrationsTestCase
{
    public function test_a_secret_is_kept_encrypted_read_back_only_as_a_secret_and_never_in_the_trail(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $store = $this->app->make(PluginStores::class)->for((int) $plugin->recordId);
        $secret = 'renewal-'.$this->ids->next()->value;
        $next = 'renewal-'.$this->ids->next()->value;

        $this->acting(static function () use ($store, $secret): void {
            $store->put('renewal', ['plain' => true]);
            $store->putSecret('renewal', $secret);
        });
        $row = DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->where('key', 'renewal')->first();
        $readBack = [$store->getSecret('renewal'), $store->get('renewal')];
        $this->acting(static function () use ($store, $next): void {
            $store->putSecret('renewal', $next);
        });

        $this->assertNotNull($row);
        $this->assertNull($row->value);
        $this->assertStringStartsWith('{enc:', (string) $row->encrypted_value);
        $this->assertStringNotContainsString($secret, (string) $row->encrypted_value);
        $this->assertSame([$secret, null], $readBack, 'A secret is read back as a secret, and is not a plain value.');
        $this->assertSame($next, $store->getSecret('renewal'));
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%'.$secret.'%')->orWhere('changes', 'like', '%'.$next.'%')->count());
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_public_id', $row->public_id)->count(), 'The change is still in the trail.');

        $this->acting(static function () use ($store): void {
            $store->put('renewal', 'plain again');
        });

        $this->assertSame(['plain again', null], [$store->get('renewal'), $store->getSecret('renewal')]);
        $this->assertNull(DB::table('plugin_store_entries')->where('public_id', $row->public_id)->value('encrypted_value'));
    }

    public function test_a_write_made_where_no_transaction_is_open_stands_at_once_and_is_in_the_trail(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $store = $this->app->make(PluginStores::class)->for((int) $plugin->recordId);
        $this->assertSame(0, DB::transactionLevel(), 'A payment plugin is called outside any transaction.');

        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($store): void {
            $store->put('sent', ['first' => 1, 'last' => 2]);
            $store->put('gone', 'soon');
            $store->forget('gone');
            $store->putSecret('kept', 'a-secret-kept-outside');
        });
        $row = DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->where('key', 'sent')->first();

        $this->assertEquals(['first' => 1, 'last' => 2], ApiTestCase::withoutTags($store->get('sent')));
        $this->assertNull($store->get('gone'));
        $this->assertSame('a-secret-kept-outside', $store->getSecret('kept'));
        $this->assertNotNull($row);
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_public_id', $row->public_id)->count(), 'The write is audited as the actor\'s doing.');
    }

    public function test_a_store_secret_under_a_retired_key_is_counted_and_encrypted_again(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $plugin = $this->enable($this->placePlugin());
        $this->useKeyring(new Keyring($retired, [], $random));
        $this->acting(function () use ($plugin): void {
            $this->app->make(PluginStores::class)->for((int) $plugin->recordId)->putSecret('token', 'kept-across-keys');
        });
        $id = (string) DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->where('key', 'token')->value('public_id');
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $secrets = $this->app->make(PluginSecrets::class);

        $counted = in_array($id, array_map(static fn (StoredSecret $secret): string => $secret->id, $secrets->underOldKeys()), true);
        $again = $this->acting(static fn (): bool => $secrets->reencrypt(new StoredSecret($id, '')));

        $this->assertTrue($counted);
        $this->assertTrue($again);
        $this->assertStringStartsWith('{enc:8.', (string) DB::table('plugin_store_entries')->where('public_id', $id)->value('encrypted_value'));
        $this->assertSame('kept-across-keys', $this->app->make(PluginStores::class)->for((int) $plugin->recordId)->getSecret('token'));
    }

    /**
     * Encrypt and decrypt with another keyring from now on.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
    }

    /**
     * Run a write as a person, in a transaction, as a plugin's call is made.
     *
     * @template T
     *
     * @param  \Closure(): T  $write  The write.
     * @return T
     */
    private function acting(\Closure $write): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction($write));
    }
}
