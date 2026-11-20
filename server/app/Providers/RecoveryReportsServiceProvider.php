<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Reports\ReportDefinition;
use App\Services\Recovery\Reports\RecoveryByStepReport;
use App\Services\Recovery\Reports\RecoveryCaseListReport;
use App\Services\Recovery\Reports\RecoveryResultsReport;
use App\Services\Reports\ReportDefinitions;
use Illuminate\Support\ServiceProvider;

/**
 * The reports of failed payments (docs/design.md PAY-31, REP-4, REP-1, REP-2): the recovery part adds to
 * the catalogue of reports the cases open at a day's end, the results of the cases opened in a period, and
 * which step led to each payment recovered in a period. Each is a definition the report engine runs, and
 * every figure is worked out from the ledger and the cases' records when it is run.
 */
final class RecoveryReportsServiceProvider extends ServiceProvider
{
    /**
     * Add the three reports to the catalogue.
     */
    public function boot(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(RecoveryCaseListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(RecoveryResultsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(RecoveryByStepReport::class));
    }
}
