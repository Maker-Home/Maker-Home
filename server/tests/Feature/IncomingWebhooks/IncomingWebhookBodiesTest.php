<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\RandomSource;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\IncomingWebhooks\IncomingWebhookBodies;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What is kept of incoming calls is encrypted again under a new master key (docs/design.md SEC-64,
 * PAY-1): the call is still worked from what was kept, and the retired key is no longer needed to read it.
 */
final class IncomingWebhookBodiesTest extends IncomingWebhooksTestCase
{
    public function test_what_is_kept_of_a_call_under_the_retired_key_is_encrypted_again_and_still_reads(): void
    {
        $plugin = $this->receiver();
        $random = $this->app->make(RandomSource::class);
        $retiredText = config('app.keyring.master_key');
        $this->assertIsString($retiredText);
        $retired = MasterKey::fromText($retiredText);
        $current = MasterKey::fromText(($retired->version + 1).':'.bin2hex(random_bytes(MasterKey::BYTES)));
        $kept = '{"record":"r","id":"kept-under-the-retired-key"}';
        $stored = DB::transaction(fn (): IncomingWebhookRow => $this->rowsOn(new Keyring($retired, [], $random))->store((int) $plugin->recordId, 'r', new IncomingWebhook($kept, 'application/json', [], new \DateTimeImmutable), $kept, true, [], 'test'));
        $store = new IncomingWebhookBodies($this->app->make(WorkingStore::class), new Keyring($current, [$retired], $random));

        $listed = array_values(array_filter(iterator_to_array($store->listUnderOldKeys(), false), static fn (StoredSecret $secret): bool => $secret->id === (string) $stored->id));
        $again = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));
        $twice = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));

        $this->assertSame([1, true, false], [count($listed), $again, $twice]);
        $this->assertStringStartsWith('{enc:'.$current->version.'.1}', (string) DB::table('incoming_webhooks')->where('id', $stored->id)->value('kept_body'));
        $this->assertSame($kept, $this->rowsOn(new Keyring($current, [], $random))->find($stored->publicId->value)?->body);
        // Under a key no other test holds: removed, so nothing another test reads is left undecryptable.
        $this->app->make(WorkingStore::class)->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->where('id', $stored->id)->delete());
    }

    /**
     * The webhook queue's rows, on a keyring of the test's own.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function rowsOn(Keyring $keyring): IncomingWebhookRows
    {
        return $this->app->make(IncomingWebhookRows::class, ['keyring' => $keyring]);
    }
}
