<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Reports\ReportDefinition;
use App\Jobs\ShadowBilling\WorkShadowBilling;
use App\Services\Reports\ReportDefinitions;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\ShadowBilling\ShadowBillingReport;
use App\Services\ShadowBilling\ShadowBillingRun;
use App\Services\ShadowBilling\ShadowChargeList;
use App\Services\ShadowBilling\ShadowCharges;
use App\Services\ShadowBilling\ShadowComparison;
use App\Services\ShadowBilling\SourceTaxReport;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The shadow billing part (docs/design.md MIG-15, MIG-40): what this system would have charged for each
 * membership the import source bills, written each day and never charged, and how it compares with what
 * the source charged. It binds nothing, and registers: the holder of references to people, so a merge
 * moves a person's shadow charges to the person kept (MEM-14); its two reports, shadow billing by day and
 * what the source taxes; and its daily job, run at the start of the organization's day.
 */
final class ShadowBillingServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ShadowBillingReport::class);
        $this->app->singleton(ShadowBillingRun::class);
        $this->app->singleton(ShadowChargeList::class);
        $this->app->singleton(ShadowCharges::class);
        $this->app->singleton(ShadowComparison::class);
        $this->app->singleton(SourceTaxReport::class);
    }

    /**
     * Register the holder of references to people, the reports and the job with its schedule.
     */
    public function boot(): void
    {
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ShadowCharges::class));

        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(ShadowBillingReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(SourceTaxReport::class));

        $this->app->make(SchedulableJobs::class)->register(WorkShadowBilling::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(WorkShadowBilling::class)->name(WorkShadowBilling::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
