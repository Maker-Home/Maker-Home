<?php

declare(strict_types=1);

namespace App\Providers;

use App\Jobs\ReadIn\ReadPayouts;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The read-in part (docs/design.md PAY-14, PAY-51, SEC-45): what the payment companies report, read in by
 * the system. For now, the payouts each payment plugin that reports them paid out, with the charges each
 * carried, read daily from where the last read stopped. It writes nothing to the ledger.
 *
 * It registers the job that reads the payouts, so a person may schedule it or run it by hand, and
 * schedules it daily.
 */
final class ReadInServiceProvider extends ServiceProvider
{
    /**
     * Register the job and schedule it.
     */
    public function boot(): void
    {
        $this->app->make(SchedulableJobs::class)->register(ReadPayouts::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(ReadPayouts::class)->name(ReadPayouts::key())->daily();
        });
    }
}
