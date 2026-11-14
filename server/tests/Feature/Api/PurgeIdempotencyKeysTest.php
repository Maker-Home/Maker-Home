<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\WorkingTable;
use App\Jobs\Api\PurgeIdempotencyKeys;
use App\Services\Api\IdempotencyKeyStore;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\StoredAnswer;
use App\Support\PublicIdGenerator;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The kept first answers to idempotency keys are purged daily once no repeat is answered from them
 * (docs/design.md API-4, SEC-64): an answer kept `idempotencyKeyHours` ago goes, a newer one stays and
 * still answers its repeat.
 */
final class PurgeIdempotencyKeysTest extends TestCase
{
    public function test_an_answer_past_the_hours_it_is_kept_for_is_purged_and_a_newer_one_still_answers(): void
    {
        $store = $this->app->make(IdempotencyKeyStore::class);
        $old = $this->claim();
        $new = $this->claim();
        DB::transaction(static function () use ($store, $old): void {
            $store->keep($old, new Response('{"secret":"shown once"}', 201));
        });
        $this->travel(IdempotencyKeyStore::DEFAULT_HOURS)->hours();
        DB::transaction(static function () use ($store, $new): void {
            $store->keep($new, new Response('{"secret":"shown once too"}', 201));
        });

        $this->app->call([new PurgeIdempotencyKeys, 'handle']);
        $answer = $store->find($new);
        $this->travelBack();

        $this->assertSame(0, DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $old->key)->count());
        $this->assertSame(1, DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $new->key)->count());
        $this->assertInstanceOf(StoredAnswer::class, $answer);
        $this->assertSame('{"secret":"shown once too"}', $answer->body);
    }

    public function test_the_purge_is_scheduled_daily(): void
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (object $event): bool => str_contains((string) ($event->description ?? ''), PurgeIdempotencyKeys::class)));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
    }

    /**
     * A claim of a caller and key of this test's own.
     */
    private function claim(): IdempotencyClaim
    {
        return new IdempotencyClaim($this->app->make(PublicIdGenerator::class)->next()->value, 'sampleOperation', 'key-'.bin2hex(random_bytes(6)), 'fingerprint');
    }
}
