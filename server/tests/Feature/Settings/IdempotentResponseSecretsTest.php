<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\WorkingTable;
use App\Services\Api\IdempotencyKeyStore;
use App\Services\Api\IdempotentResponseSecrets;
use App\Services\Api\ResponseAuthorizationsColumn;
use App\Services\Audit\WorkingStore;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\StoredResponse;
use App\Support\PublicIdGenerator;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The kept first answers to idempotency keys are encrypted again under a new master key (docs/design.md
 * SEC-64, API-4): a repeat after the replacement is still answered with the first answer, and the
 * retired key is no longer needed to read it.
 */
final class IdempotentResponseSecretsTest extends TestCase
{
    public function test_a_kept_answer_under_the_retired_key_is_encrypted_again_and_still_answers_a_repeat(): void
    {
        $random = $this->app->make(RandomSource::class);
        $retiredText = config('app.keyring.master_key');
        $this->assertIsString($retiredText);
        $retired = MasterKey::fromText($retiredText);
        $current = MasterKey::fromText(($retired->version + 1).':'.bin2hex(random_bytes(MasterKey::BYTES)));
        $claim = new IdempotencyClaim($this->app->make(PublicIdGenerator::class)->next()->value, 'sampleOperation', 'key-'.bin2hex(random_bytes(6)), 'fingerprint');
        DB::transaction(function () use ($retired, $random, $claim): void {
            $this->keeper(new Keyring($retired, [], $random))->keep($claim, new Response('{"secret":"shown once"}', 201));
        });
        $row = DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $claim->key)->first();
        $this->assertNotNull($row);
        $store = new IdempotentResponseSecrets($this->app->make(WorkingStore::class), new Keyring($current, [$retired], $random));

        $listed = array_values(array_filter(iterator_to_array($store->listUnderOldKeys(), false), static fn (StoredSecret $secret): bool => $secret->id === (string) $row->id));
        $again = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));
        $twice = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));

        $this->assertCount(1, $listed);
        $this->assertTrue($again);
        $this->assertFalse($twice);
        $this->assertStringStartsWith('{enc:'.$current->version.'.1}', (string) DB::table(WorkingTable::IdempotencyKeys->value)->where('id', $row->id)->value('body'));
        $response = $this->keeper(new Keyring($current, [], $random))->find($claim);
        $this->assertInstanceOf(StoredResponse::class, $response);
        $this->assertSame('{"secret":"shown once"}', $response->body);
        // Under a key no other test holds: removed, so nothing another test reads is left undecryptable.
        $this->app->make(WorkingStore::class)->write(WorkingTable::IdempotencyKeys, static fn (Builder $table): int => $table->where('id', $row->id)->delete());
    }

    /**
     * The working store of kept answers, on a keyring of the test's own.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function keeper(Keyring $keyring): IdempotencyKeyStore
    {
        return new IdempotencyKeyStore($this->app->make(WorkingStore::class), $keyring, $this->app->make(ClockInterface::class), $this->app->make(SettingsReader::class), $this->app->make(ResponseAuthorizationsColumn::class));
    }
}
