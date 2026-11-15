<?php

declare(strict_types=1);

namespace App\Jobs\CheckoutGuard;

use App\Services\CheckoutGuard\CheckoutAttemptCounts;
use App\Services\CheckoutGuard\CheckoutConditions;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Removes the counts and the claims of the checkout guard older than the window the guard lists from and
 * a day more (docs/design.md SEC-12, AUD-1): the guard reads only its window, the day leaves a window
 * made longer something to read, and while a pause the guard made by itself holds, the window in which it
 * began is kept, so the sources that made it can still be listed. The checkout guard part schedules it
 * hourly; it carries no data, so a run is the same whenever it comes. It is not a queued job: the
 * scheduler runs it in the tick, so the run row the tick writes is the purge's own.
 */
final readonly class PurgeCheckoutAttemptCounts
{
    /**
     * Purge.
     *
     * @param  CheckoutAttemptCounts  $counts  The counts.
     * @param  CheckoutConditions  $conditions  The window.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(CheckoutAttemptCounts $counts, CheckoutConditions $conditions, ClockInterface $clock, LoggerInterface $log): void
    {
        $before = $conditions->listedFrom(CarbonImmutable::instance($clock->now())->utc())->subDay();
        $removed = $counts->purge($before);
        $log->info('Checkout attempt counts purged', ['removed' => $removed]);
    }
}
