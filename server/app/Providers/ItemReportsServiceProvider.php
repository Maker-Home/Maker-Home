<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Reports\ReportDefinition;
use App\Services\Items\Reports\ExpiredItemUnitsReport;
use App\Services\Items\Reports\IncludedUnitsReport;
use App\Services\Items\Reports\IncomeByItemReport;
use App\Services\Items\Reports\ItemsExpiringSoonReport;
use App\Services\Items\Reports\ItemUnitsByItemReport;
use App\Services\Items\Reports\RecurringItemsByStateReport;
use App\Services\Reports\ReportDefinitions;
use Illuminate\Support\ServiceProvider;

/**
 * The storage reports (docs/design.md SVC-7, REP-1 to REP-3): the items part adds to the catalogue of
 * reports the holdings by state, those expired or ended with their unit still occupied, those expiring
 * soon, the units of each item with its waiting count, the income of each item over a period, and the
 * units included by plan, role and certification. Each is a definition the report engine runs, for any
 * day or period.
 */
final class ItemReportsServiceProvider extends ServiceProvider
{
    /**
     * Add the six reports to the catalogue.
     */
    public function boot(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(RecurringItemsByStateReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ExpiredItemUnitsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ItemsExpiringSoonReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ItemUnitsByItemReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(IncomeByItemReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(IncludedUnitsReport::class));
    }
}
