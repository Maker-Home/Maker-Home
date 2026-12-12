<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\RandomSource;
use App\Enums\WorkingTable;
use App\Services\IncomingWebhooks\IncomingWebhookDigestKey;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The key the record of an incoming call is digested under (docs/design.md INT-9, R352, SEC-64): its
 * first value is the key the digests were made under before, so no stored digest changed; and across a
 * replacement of the master key, once the store is encrypted again and the retired key has left, two
 * calls about one record keep one digest, so a failed one still holds the later one.
 */
final class IncomingWebhookDigestKeyTest extends IncomingWebhooksTestCase
{
    public function test_its_first_value_is_the_key_the_digests_were_made_under_before(): void
    {
        $keyring = $this->app->make(Keyring::class);

        $this->assertSame(hash_hmac('sha256', 'tok_before', $keyring->derivedKey(new KeyPurpose(IncomingWebhookDigestKey::FIRST_KEY_PURPOSE_NAME, 1))), $this->recordKey('tok_before'));
    }

    public function test_two_calls_about_one_record_keep_one_digest_across_a_replacement_of_the_master_key_and_the_failed_one_holds_the_later(): void
    {
        $plugin = $this->receiver();
        $token = 'card_'.$this->ids->next()->value;
        $this->script->failProcessing($plugin->name(), 'before');
        $this->signed($plugin, ['record' => $token, 'id' => 'before'])->assertStatus(204);
        $this->workCalls($plugin->id);
        $this->assertSame('failed', $this->rows($plugin)[0]->state);
        $random = $this->app->make(RandomSource::class);
        $retired = MasterKey::fromText((string) config('app.keyring.master_key'));
        $current = MasterKey::fromText(($retired->version + 1).':'.bin2hex(random_bytes(MasterKey::BYTES)));
        $held = $this->app->make(Keyring::class);

        // Rolled back at the end, so the one key every test digests under stays under the run's own master key.
        DB::beginTransaction();
        try {
            $this->useKeyring(new Keyring($current, [$retired], $random));
            $store = $this->app->make(IncomingWebhookDigestKey::class);
            $listed = $store->listUnderOldKeys();
            $this->assertCount(1, $listed, 'The key under the retired master key is listed to be encrypted again.');
            $this->assertTrue($store->reencrypt($listed[0]));
            $this->assertSame([], $store->listUnderOldKeys());
            $this->assertStringStartsWith('{enc:'.$current->version.'.1}', (string) DB::table(WorkingTable::IncomingWebhookDigestKeys->value)->value('encrypted_key'));
            $this->useKeyring(new Keyring($current, [], $random));
            $rows = $this->app->make(IncomingWebhookRows::class);
            $call = (string) json_encode(['record' => $token, 'id' => 'after']);
            $after = $rows->store((int) $plugin->recordId, $rows->recordKeyOf($token), new IncomingWebhook($call, 'application/json', [], CarbonImmutable::now()->toDateTimeImmutable()), $call, true, [], 'test');
            $next = $rows->next((int) $plugin->recordId, $rows->recordKeyOf($token));

            $this->assertSame([$this->rows($plugin)[0]->record_key, $this->rows($plugin)[0]->record_key], array_column($this->rows($plugin), 'record_key'), 'The call after the replacement is about the same record as the one before.');
            $this->assertNotNull($next);
            $this->assertSame(['failed', $this->rows($plugin)[0]->public_id], [$next->state->value, $next->publicId->value], 'The failed call before the replacement still holds the call after it.');
            $this->assertNotSame($after->publicId->value, $next->publicId->value);
        } finally {
            DB::rollBack();
            $this->useKeyring($held);
        }
    }

    /**
     * Give the application a keyring, as a process started on other keys holds it.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->swap(Keyring::class, $keyring);
        $this->app->forgetInstance(IncomingWebhookDigestKey::class);
    }
}
