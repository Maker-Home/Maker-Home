<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\ProviderNonsense;
use App\Services\Integrations\OwnProviderCache;
use App\Services\Integrations\ProviderClaims;
use App\Services\RateLimits\AfterTransactions;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A provider's memory as production keeps it (docs/design.md INT-6, R102, SEC-45): in Laravel's cache
 * store in the database, with the real writer outside transactions. Each provider reads only its own
 * keys; a value put inside a transaction that then rolls back, as the door's refusal does, is read by the
 * next call; a value runs out when its time is up; a claim stands at once for every call, inside an
 * open transaction and through its rollback, until it runs out; and a time out of range is the provider's
 * nonsense.
 */
final class OwnProviderCacheTest extends TestCase
{
    public function test_two_providers_keep_one_key_apart(): void
    {
        $first = $this->cacheOf(1_000_001);
        $second = $this->cacheOf(1_000_002);

        $first->put('signingCertificate', 'first', 60);
        $second->put('signingCertificate', 'second', 60);

        $this->assertSame('first', $first->get('signingCertificate'));
        $this->assertSame('second', $second->get('signingCertificate'));
        $this->assertNull($this->cacheOf(1_000_003)->get('signingCertificate'));
    }

    public function test_a_value_put_inside_a_transaction_that_rolls_back_is_read_by_the_next_call(): void
    {
        $cache = $this->cacheOf(1_000_011);

        DB::beginTransaction();
        $cache->put('fetched', 'kept', 60);
        DB::rollBack();

        $this->assertSame('kept', $this->cacheOf(1_000_011)->get('fetched'));
    }

    public function test_a_value_runs_out_when_its_time_is_up(): void
    {
        $cache = $this->cacheOf(1_000_021);
        $cache->put('mark', '1', 60);

        $this->travel(61)->seconds();

        $this->assertNull($cache->get('mark'));
    }

    public function test_a_claim_stands_at_once_inside_a_transaction_and_through_its_rollback_and_runs_out(): void
    {
        $providerRecordId = 1_000_040 + random_int(0, 1_000_000);
        $cache = $this->cacheOf($providerRecordId);

        DB::beginTransaction();
        $first = $cache->claim('fetch', 60);
        $again = $this->cacheOf($providerRecordId)->claim('fetch', 60);
        DB::rollBack();
        $afterRollback = $this->cacheOf($providerRecordId)->claim('fetch', 60);
        $other = $this->cacheOf($providerRecordId)->claim('another', 60);
        $this->travel(61)->seconds();
        $runOut = $this->cacheOf($providerRecordId)->claim('fetch', 60);

        $this->assertSame([true, false, false, true, true], [$first, $again, $afterRollback, $other, $runOut]);
    }

    public function test_the_claims_the_container_makes_on_the_database_store_stand_through_a_rollback_of_the_request_s_transaction(): void
    {
        config(['cache.default' => 'database']);
        $this->app->forgetInstance(ProviderClaims::class);
        $claims = $this->app->make(ProviderClaims::class);
        $key = 'wiring-'.bin2hex(random_bytes(6));

        DB::beginTransaction();
        $first = $claims->claim($key, 60);
        $again = $claims->claim($key, 60);
        DB::rollBack();
        $afterRollback = $claims->claim($key, 60);

        $this->assertSame([true, false, false], [$first, $again, $afterRollback], 'A claim is written on a connection of its own, which the rollback does not reach.');
    }

    public function test_a_time_out_of_range_is_the_provider_s_nonsense(): void
    {
        $this->expectException(ProviderNonsense::class);

        $this->cacheOf(1_000_031)->put('mark', '1', OwnProviderCache::MAX_SECONDS + 1);
    }

    /**
     * One provider's memory, in the cache store in the database, as production keeps it.
     *
     * @param  int  $providerRecordId  The provider's record.
     */
    private function cacheOf(int $providerRecordId): OwnProviderCache
    {
        /** @var Repository $store The cache store in the database. */
        $store = $this->app->make('cache')->store('database');

        config(['database.connections.claimsOfTheTest' => config('database.connections.'.config('database.default'))]);
        $claims = ProviderClaims::onConnectionOfTheirOwn(DB::connection('claimsOfTheTest'), 'test-'.$providerRecordId.'-');

        return new OwnProviderCache($store, $this->app->make(AfterTransactions::class), $providerRecordId, $claims);
    }
}
