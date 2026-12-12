<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Activity\ActivityType;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TaskListKey;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Services\Activity\ActivitySources;
use App\Services\Includes\RecordIncludes;
use App\Services\Ledger\AccountInvoicesInclude;
use App\Services\Ledger\AccountPaymentsInclude;
use App\Services\Ledger\CreditPayoutOrderPathResolver;
use App\Services\Ledger\InvoiceActivitySource;
use App\Services\Ledger\InvoicePathResolver;
use App\Services\Ledger\InvoiceRecordResource;
use App\Services\Ledger\InvoiceSearchSource;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\LedgerReferenceHolder;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Ledger\PayerLegalNameColumns;
use App\Services\Ledger\PayerLegalNames;
use App\Services\Ledger\PayerListVisibility;
use App\Services\Ledger\PayerVisibility;
use App\Services\Ledger\PaymentActivitySource;
use App\Services\Ledger\PaymentPathResolver;
use App\Services\Ledger\PaymentRecordResource;
use App\Services\Ledger\PaymentsAwaitingDecision;
use App\Services\Ledger\PaymentSearchSource;
use App\Services\Ledger\PayoutOrders;
use App\Services\Ledger\PayoutReauthenticationWords;
use App\Services\Ledger\ReceiptSentences;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Ledger\LedgerSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

/**
 * The ledger part (docs/design.md PAY-5, PAY-12, PAY-13, PAY-16, PAY-19, PAY-41, PAY-42, P7): invoices,
 * payments, refunds, credits and payouts of credit, written by {@see Ledger} alone and read through
 * {@see LedgerReader}, every figure derived from the rows when asked.
 *
 * It declares how long an order to pay credit out waits; binds the writer, the reader and the registry of
 * what follows a paid line; resolves the path
 * parameters `invoiceId`, `paymentId` and `creditPayoutOrderId`; registers its holder of references to
 * people for a merge; declares the treasurer's task list of payments kept as credit awaiting a decision
 * ({@see PaymentsAwaitingDecision}); declares its three notices; and gives the reauthentication's page the words of a payout
 * order, its amount and its payer, so the person proving knows what they confirm (SEC-59), to a person
 * who may confirm it and be given its payer alone (SEC-10).
 */
final class LedgerServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PaidLineHandlers::class);
        $this->app->singleton(ReceiptSentences::class);
        $this->app->singleton(LedgerReader::class);
        $this->app->singleton(Ledger::class);
        $this->app->singleton(LedgerNotices::class);
        $this->app->singleton(PayerLegalNameColumns::class);
        $this->app->singleton(AccountInvoicesInclude::class);
        $this->app->singleton(AccountPaymentsInclude::class);
        $this->app->singleton(CreditPayoutOrderPathResolver::class);
        $this->app->singleton(InvoicePathResolver::class);
        $this->app->singleton(InvoiceSearchSource::class);
        $this->app->singleton(LedgerPeriods::class);
        $this->app->singleton(LedgerReferenceHolder::class);
        $this->app->singleton(PayerLegalNames::class);
        $this->app->singleton(PayerListVisibility::class);
        $this->app->singleton(PayerVisibility::class);
        $this->app->singleton(PaymentPathResolver::class);
        $this->app->singleton(PaymentSearchSource::class);
        $this->app->singleton(PaymentsAwaitingDecision::class);
        $this->app->singleton(PayoutOrders::class);
        $this->app->singleton(PayoutReauthenticationWords::class);
        $this->app->singleton(InvoiceRecordResource::class);
    }

    /**
     * Declare the part's settings with their floors, resolve its path parameters, add its activity sources,
     * and register its holder, its notices and its words for a reauthentication.
     */
    public function boot(): void
    {
        $this->app->make(RecordIncludes::class)->add(AccountInclude::Invoices, fn (): RecordInclude => $this->app->make(AccountInvoicesInclude::class));
        $this->app->make(RecordIncludes::class)->add(AccountInclude::Payments, fn (): RecordInclude => $this->app->make(AccountPaymentsInclude::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Invoices, fn (): SearchSource => $this->app->make(InvoiceSearchSource::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Payments, fn (): SearchSource => $this->app->make(PaymentSearchSource::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('invoiceId', fn (): PathRecordResolver => $this->app->make(InvoicePathResolver::class));
        $paths->register('paymentId', fn (): PathRecordResolver => $this->app->make(PaymentPathResolver::class));
        $paths->registerResource(InvoiceRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(InvoiceRecordResource::class));
        $paths->registerResource(PaymentRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(PaymentRecordResource::class));
        $paths->register('creditPayoutOrderId', fn (): PathRecordResolver => $this->app->make(CreditPayoutOrderPathResolver::class));

        $caller = function (): Caller {
            try {
                return Caller::of($this->app->make(Request::class));
            } catch (\LogicException) {
                return Caller::nobody();
            }
        };
        $this->app->make(ActivitySources::class)->add(ActivityType::Invoice, fn (): ActivitySource => $this->app->make(InvoiceActivitySource::class, ['caller' => $caller]));
        $this->app->make(ActivitySources::class)->add(ActivityType::Payment, fn (): ActivitySource => $this->app->make(PaymentActivitySource::class, ['caller' => $caller]));

        $this->app->make(PersonFieldRecords::class)->add(Invoice::class, Payment::class);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(LedgerReferenceHolder::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::PaymentsWithNoMember, 'Unmatched payments', [TaskListKey::PaymentsWithNoMember->startingRole()], fn (): TaskListReader => $this->app->make(PaymentsAwaitingDecision::class)));

        foreach (LedgerSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (LedgerNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->afterResolving(ReauthenticationWords::class, function (ReauthenticationWords $words): void {
            $words->describe('creditPayoutOrderId', fn (string $orderId, Caller $caller): ?string => $this->app->make(PayoutReauthenticationWords::class)->words($orderId, $caller));
        });
    }
}
