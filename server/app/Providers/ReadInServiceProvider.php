<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Reports\ReportDefinition;
use App\Jobs\ReadIn\ReadExternalSales;
use App\Jobs\ReadIn\ReadPayouts;
use App\Jobs\ReadIn\ReadProviderTransactions;
use App\Models\ReadIn\ExternalSale;
use App\Models\ReadIn\ExternalSaleRefund;
use App\Models\ReadIn\Payout;
use App\Models\ReadIn\PayoutItem;
use App\Models\ReadIn\ProviderTransaction;
use App\Services\Audit\AuditRecordNames;
use App\Services\ReadIn\ExternalSaleReading;
use App\Services\ReadIn\ExternalSales;
use App\Services\ReadIn\ExternalSalesReport;
use App\Services\ReadIn\ExternalSalesTable;
use App\Services\ReadIn\PayoutReading;
use App\Services\ReadIn\PayoutReconciliationReport;
use App\Services\ReadIn\Payouts;
use App\Services\ReadIn\ProviderTransactionReading;
use App\Services\ReadIn\ProviderTransactions;
use App\Services\ReadIn\ProviderTransactionsTable;
use App\Services\ReadIn\ReadInMarks;
use App\Services\ReadIn\ReadInReferenceHolder;
use App\Services\ReadIn\Reconciliation;
use App\Services\ReadIn\ReconciliationDifferencesReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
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
        $this->app->singleton(ExternalSalesTable::class);
        $this->app->singleton(ProviderTransactionsTable::class);
        $this->app->singleton(ProviderTransactionReading::class);
        $this->app->singleton(ProviderTransactions::class);
        $this->app->singleton(ExternalSaleReading::class);
        $this->app->singleton(ExternalSales::class);
        $this->app->singleton(ExternalSalesReport::class);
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
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A sale is named by its amount and its day, a payout and a transaction by the payment company's own id for each.
        $recordNames->addNamedBy(ExternalSale::class, AuditRecordNames::each(static fn (ExternalSale $sale): string => LedgerAmounts::words(new Money($sale->amount, $sale->currency)).' on '.AuditRecordNames::dayWords($sale->sold_on)));
        $recordNames->addNamedBy(Payout::class, AuditRecordNames::each(static fn (Payout $payout): string => $payout->provider_reference));
        $recordNames->addNamedBy(ProviderTransaction::class, AuditRecordNames::each(static fn (ProviderTransaction $transaction): string => $transaction->provider_reference));
        $recordNames->addThroughParent(ExternalSaleRefund::class, PayoutItem::class);
        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(ReadPayouts::class);
        $jobs->register(ReadExternalSales::class);
        $jobs->register(ReadProviderTransactions::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(ReadPayouts::class)->name(ReadPayouts::key())->daily();
            $schedule->job(ReadExternalSales::class)->name(ReadExternalSales::key())->daily();
            $schedule->job(ReadProviderTransactions::class)->name(ReadProviderTransactions::key())->daily();
        });

        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(PayoutReconciliationReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ReconciliationDifferencesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ExternalSalesReport::class));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReadInReferenceHolder::class));
    }
}
