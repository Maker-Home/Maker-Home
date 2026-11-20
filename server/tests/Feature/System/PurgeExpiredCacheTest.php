<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Jobs\System\PurgeExpiredCache;
use App\Services\Scheduling\BuiltInSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The hourly purge of the cache's expired entries (docs/design.md D154, R128): an entry whose time is past
 * goes, though nothing read its key again, and one still in its time stays.
 */
final class PurgeExpiredCacheTest extends TestCase
{
    public function test_the_purge_is_scheduled_hourly_by_the_system_part(): void
    {
        $hourly = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->expression === '0 * * * *') {
                $hourly[] = BuiltInSchedule::keyOf($event);
            }
        }

        $this->assertContains(PurgeExpiredCache::class, $hourly);
    }

    public function test_an_expired_note_is_gone_after_the_purge_and_one_in_its_time_stays(): void
    {
        $cache = $this->app->make(CacheFactory::class)->store('database');
        $forSeconds = 'aNoteForSeconds.'.Str::random(16);
        $forAnHour = 'aNoteForAnHour.'.Str::random(16);
        $cache->put($forSeconds, ['session' => 1, 'address' => '/signIn/security'], 10);
        $cache->put($forAnHour, ['session' => 2, 'address' => '/signIn/security'], 3600);
        $this->travel(11)->seconds();
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        $this->app->call([new PurgeExpiredCache, 'handle']);

        $this->assertSame(0, $this->rowsOf($forSeconds), 'The expired note is gone, though its key was never read again.');
        $this->assertSame(1, $this->rowsOf($forAnHour), 'A note in its time stays.');
        $this->assertTrue($log->has('info', 'Expired cache entries purged'));
    }

    /**
     * How many rows of the cache's table hold a key.
     *
     * @param  string  $key  The key as the cache was given it.
     */
    private function rowsOf(string $key): int
    {
        return DB::table('cache')->where('key', config('cache.prefix').$key)->count();
    }
}
