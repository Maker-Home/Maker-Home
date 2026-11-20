<?php

declare(strict_types=1);

namespace App\Jobs\System;

use App\Services\System\ExpiredCacheEntries;
use Psr\Log\LoggerInterface;

/**
 * Removes the cache's entries whose time is past ({@see ExpiredCacheEntries}). The system part's
 * service provider schedules it hourly, since the rate limits' counts of failures are a row for each
 * source, class and minute, each past its time within minutes; it carries no data, so a run is the same
 * whenever it comes. It is not a
 * queued job: the scheduler runs it in the tick, so the run row the tick writes is the purge's own, with
 * its real end and its error.
 */
final readonly class PurgeExpiredCache
{
    /**
     * Purge.
     *
     * @param  ExpiredCacheEntries  $entries  The cache's expired entries.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ExpiredCacheEntries $entries, LoggerInterface $log): void
    {
        $log->info('Expired cache entries purged', ['removed' => $entries->purge()]);
    }
}
