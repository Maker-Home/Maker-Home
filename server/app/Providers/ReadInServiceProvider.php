<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Reports\ReportDefinition;
use App\Jobs\ReadIn\ReadPayouts;
use App\Services\ReadIn\PayoutReconciliationReport;
use App\Services\ReadIn\ReconciliationDifferencesReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The read-in part (docs/design.md PAY-14, PAY-51, SEC-45): what the payment companies report, read in by
 * the system. For now, the payouts each payment plugin that reports them paid out, with the charges each
 * carried, read daily from where the last read stopped, and the reconciliation that sets them beside the
 * ledger. It writes nothing to the ledger.
 *
 * It registers the job that reads the payouts, so a person may schedule it or run it by hand, schedules
 * it daily, and adds the two reports of the reconciliation to the catalogue of reports.
 */
final class ReadInServiceProvider extends ServiceProvider
{
    /**
     * Register the job, schedule it, and add the reports.
     */
    public function boot(): void
    {
        $this->app->make(SchedulableJobs::class)->register(ReadPayouts::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(ReadPayouts::class)->name(ReadPayouts::key())->daily();
        });

        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(PayoutReconciliationReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ReconciliationDifferencesReport::class));
    }
}
