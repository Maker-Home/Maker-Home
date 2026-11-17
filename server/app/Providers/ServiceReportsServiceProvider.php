<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Reports\ReportDefinition;
use App\Services\Reports\ReportDefinitions;
use App\Services\Services\Reports\ExpiredServiceUnitsReport;
use App\Services\Services\Reports\ServiceHoldingsByStateReport;
use App\Services\Services\Reports\ServicesExpiringSoonReport;
use App\Services\Services\Reports\ServiceUnitsByServiceReport;
use Illuminate\Support\ServiceProvider;

/**
 * The storage reports (docs/design.md SVC-7, REP-1 to REP-3): the services part adds to the catalogue of
 * reports the holdings by state, those expired or ended with their unit still occupied, those expiring
 * soon, and the units of each service. Each is a definition the report engine runs, for any day.
 */
final class ServiceReportsServiceProvider extends ServiceProvider
{
    /**
     * Add the four reports to the catalogue.
     */
    public function boot(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(ServiceHoldingsByStateReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ExpiredServiceUnitsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ServicesExpiringSoonReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ServiceUnitsByServiceReport::class));
    }
}
