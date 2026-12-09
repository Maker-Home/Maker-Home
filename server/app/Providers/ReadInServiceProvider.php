<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Reports\ReportDefinition;
use App\Jobs\ReadIn\ReadCompanyTransactions;
use App\Jobs\ReadIn\ReadOutsideSales;
use App\Jobs\ReadIn\ReadPayouts;
use App\Services\ReadIn\CompanyTransactionReading;
use App\Services\ReadIn\CompanyTransactions;
use App\Services\ReadIn\CompanyTransactionsTable;
use App\Services\ReadIn\OutsideSaleReading;
use App\Services\ReadIn\OutsideSales;
use App\Services\ReadIn\OutsideSalesReport;
use App\Services\ReadIn\OutsideSalesTable;
use App\Services\ReadIn\PayoutReading;
use App\Services\ReadIn\PayoutReconciliationReport;
use App\Services\ReadIn\Payouts;
use App\Services\ReadIn\ReadInMarks;
use App\Services\ReadIn\ReadInReferenceHolder;
use App\Services\ReadIn\Reconciliation;
use App\Services\ReadIn\ReconciliationDifferencesReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The read-in part (docs/design.md PAY-14, PAY-51, PAY-61 to PAY-63, SEC-45): what the payment companies
 * report, read in by the system. The payouts each payment plugin that reports them paid out, with the
 * charges each carried, and the reconciliation that sets them beside the ledger; and the sales taken at
 * each payment company that reports them outside this system, such as at its own register, with what was
 * given back of each, written to this part's own tables and never to the ledger; and the charges and
 * refunds, one by one, of each payment company that lists them, for one that reports no payout. Each is
 * read daily from where the last read stopped. Nothing here writes to the ledger or changes anybody's
 * standing.
 *
 * It registers the jobs that read the payouts, the sales and the transactions, so a person may schedule
 * them or run them by hand, schedules each daily, adds the two reports of the reconciliation and the report of the sales to the
 * catalogue of reports, and registers the part's holder of references to people, for a merge.
 */
final class ReadInServiceProvider extends ServiceProvider
{
    /**
     * Bind the guards that ask whether the sales' tables and the transactions' table are there, once for
     * the process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(OutsideSalesTable::class);
        $this->app->singleton(CompanyTransactionsTable::class);
        $this->app->singleton(CompanyTransactionReading::class);
        $this->app->singleton(CompanyTransactions::class);
        $this->app->singleton(OutsideSaleReading::class);
        $this->app->singleton(OutsideSales::class);
        $this->app->singleton(OutsideSalesReport::class);
        $this->app->singleton(PayoutReading::class);
        $this->app->singleton(PayoutReconciliationReport::class);
        $this->app->singleton(Payouts::class);
        $this->app->singleton(ReadInMarks::class);
        $this->app->singleton(ReadInReferenceHolder::class);
        $this->app->singleton(Reconciliation::class);
        $this->app->singleton(ReconciliationDifferencesReport::class);
    }

    /**
     * Register the jobs, schedule them, add the reports and register the holder.
     */
    public function boot(): void
    {
        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(ReadPayouts::class);
        $jobs->register(ReadOutsideSales::class);
        $jobs->register(ReadCompanyTransactions::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(ReadPayouts::class)->name(ReadPayouts::key())->daily();
            $schedule->job(ReadOutsideSales::class)->name(ReadOutsideSales::key())->daily();
            $schedule->job(ReadCompanyTransactions::class)->name(ReadCompanyTransactions::key())->daily();
        });

        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(PayoutReconciliationReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ReconciliationDifferencesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(OutsideSalesReport::class));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReadInReferenceHolder::class));
    }
}
