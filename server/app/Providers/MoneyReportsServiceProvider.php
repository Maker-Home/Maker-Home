<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Metrics\MetricSource;
use App\Contracts\Reports\ReportDefinition;
use App\Services\Metrics\MetricSources;
use App\Services\Reports\Money\AccountingExportReport;
use App\Services\Reports\Money\AgedReceivablesReport;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\PaymentsCollectedMetric;
use App\Services\Reports\Money\RefundsAndDisputesReport;
use App\Services\Reports\Money\SalesTaxReport;
use App\Services\Reports\ReportDefinitions;
use Illuminate\Support\ServiceProvider;

/**
 * The money reports (docs/design.md REP-4, REP-1, PAY-15, PAY-69, D310): the ledger adds to the catalogue
 * of reports income by type, sales tax, aged receivables, refunds and disputes, and the accounting file.
 * Each is a definition the report engine runs, reading the ledger over a period or at a day's end, and
 * every figure is worked out from the ledger's rows when it is run. It adds the metric of the money
 * collected this month to the catalogue of metrics.
 */
final class MoneyReportsServiceProvider extends ServiceProvider
{
    /**
     * Add the five reports to the catalogue, and the metric of the money collected.
     */
    public function boot(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(IncomeByTypeReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(SalesTaxReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AgedReceivablesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(RefundsAndDisputesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AccountingExportReport::class));
        $this->app->make(MetricSources::class)->add(fn (): MetricSource => $this->app->make(PaymentsCollectedMetric::class));
    }
}
