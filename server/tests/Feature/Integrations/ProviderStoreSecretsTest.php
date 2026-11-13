<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\RandomSource;
use App\Services\Integrations\ProviderSecrets;
use App\Services\Integrations\ProviderStores;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A secret a provider keeps in its own store (docs/design.md INT-6, SEC-4, SEC-64, AUD-9): encrypted in a
 * column of its own, read back only as a secret, never held by the audit trail, and encrypted again when
 * the master key is replaced.
 */
final class ProviderStoreSecretsTest extends IntegrationsTestCase
{
    public function test_a_secret_is_kept_encrypted_read_back_only_as_a_secret_and_never_in_the_trail(): void
    {
        $provider = $this->enable($this->placeProvider());
        $store = $this->app->make(ProviderStores::class)->for((int) $provider->recordId);
        $secret = 'renewal-'.$this->ids->next()->value;
        $next = 'renewal-'.$this->ids->next()->value;

        $this->acting(static function () use ($store, $secret): void {
            $store->put('renewal', ['plain' => true]);
            $store->putSecret('renewal', $secret);
        });
        $row = DB::table('provider_store_entries')->where('provider_id', $provider->recordId)->where('key', 'renewal')->first();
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
        $this->assertNull(DB::table('provider_store_entries')->where('public_id', $row->public_id)->value('encrypted_value'));
    }

    public function test_a_store_secret_under_a_retired_key_is_counted_and_encrypted_again(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $provider = $this->enable($this->placeProvider());
        $this->useKeyring(new Keyring($retired, [], $random));
        $this->acting(function () use ($provider): void {
            $this->app->make(ProviderStores::class)->for((int) $provider->recordId)->putSecret('token', 'kept-across-keys');
        });
        $id = (string) DB::table('provider_store_entries')->where('provider_id', $provider->recordId)->where('key', 'token')->value('public_id');
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $secrets = $this->app->make(ProviderSecrets::class);

        $counted = in_array($id, array_map(static fn (StoredSecret $secret): string => $secret->id, $secrets->underOldKeys()), true);
        $again = $this->acting(static fn (): bool => $secrets->reencrypt(new StoredSecret($id, '')));

        $this->assertTrue($counted);
        $this->assertTrue($again);
        $this->assertStringStartsWith('{enc:8.', (string) DB::table('provider_store_entries')->where('public_id', $id)->value('encrypted_value'));
        $this->assertSame('kept-across-keys', $this->app->make(ProviderStores::class)->for((int) $provider->recordId)->getSecret('token'));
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
     * Run a write as a person, in a transaction, as a provider's call is made.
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
