<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The entries of Laravel's database cache whose time is past (docs/design.md D154, R128): the working
 * store of the cache's own table. The cache removes an expired entry only when its key is read again, and
 * many keys never are: the notes a press leaves for a few seconds, each used code's claim, each passkey
 * challenge never answered, each rate limit counter of a source that never came back. So they are removed
 * here, by the daily purge the system part schedules, and an entry still in its time is never touched.
 */
final readonly class ExpiredCacheEntries
{
    /**
     * @param  WorkingStore  $store  Writes the cache's table.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * Remove every entry whose time is past.
     *
     * @return int How many were removed.
     */
    public function purge(): int
    {
        $now = $this->clock->now()->getTimestamp();

        return $this->store->write(WorkingTable::Cache, static fn (Builder $entries): int => $entries->where('expiration', '<=', $now)->delete());
    }
}
