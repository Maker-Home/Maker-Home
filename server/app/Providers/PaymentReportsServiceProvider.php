<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Ledger\RefundsUnderWay;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\Capability;
use App\Enums\Ledger\PaymentInclude;
use App\Enums\PaymentReports\DisputeInclude;
use App\Enums\PaymentReports\RefundOrderInclude;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Jobs\PaymentReports\MatchKeptPaymentReports;
use App\Jobs\PaymentReports\SettlePendingRefunds;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeEvent;
use App\Models\PaymentReports\DisputeNote;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Integrations\PluginDependents;
use App\Services\PaymentReports\AutomaticRefunds;
use App\Services\PaymentReports\DisputeNotesInclude;
use App\Services\PaymentReports\DisputeNotices;
use App\Services\PaymentReports\DisputePathResolver;
use App\Services\PaymentReports\Disputes;
use App\Services\PaymentReports\DisputesTaskList;
use App\Services\PaymentReports\ImportedPaymentsPlugins;
use App\Services\PaymentReports\KeptPaymentReports;
use App\Services\PaymentReports\OwnCancelGiveBacks;
use App\Services\PaymentReports\PayerOfDisputeHook;
use App\Services\PaymentReports\PaymentOpenRefundOrdersInclude;
use App\Services\PaymentReports\PaymentReportsReferenceHolder;
use App\Services\PaymentReports\PaymentReportTaker;
use App\Services\PaymentReports\PaymentResources;
use App\Services\PaymentReports\ProviderReferences;
use App\Services\PaymentReports\RefundedTerms;
use App\Services\PaymentReports\RefundHolds;
use App\Services\PaymentReports\RefundOrderedByColumn;
use App\Services\PaymentReports\RefundOrderLinesInclude;
use App\Services\PaymentReports\RefundOrderList;
use App\Services\PaymentReports\RefundOrderPathResolver;
use App\Services\PaymentReports\RefundOrderRecordResource;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundReauthenticationWords;
use App\Services\PaymentReports\RefundSettling;
use App\Services\PaymentReports\RefundWorker;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The payment reports part (PAY-10, PAY-11, PAY-20, PAY-50, INT-16, SEC-59): refunds,
 * ordered and confirmed and carried out by a worker on the task list of calls to a payment company, as a charge
 * is; what payment plugins report, taken inside each incoming call's transaction; and the disputes.
 *
 * Its taker of reports stands in place of the stand-in that takes none ({@see PaymentReports}); the terms
 * given back have their paid-through day moved back ({@see RefundedTerms}); and what refunds under way
 * hold is what the ledger's writer asks ({@see RefundsUnderWay}). A refund order can be confirmed for a
 * set time, a setting. The reauthentication's page is given the words of a refund order, its amount and
 * its payer, to a person who may confirm it and be given its payer alone (SEC-59, SEC-10). A plugin with
 * a refund under way is not switched off. Refunds waiting on a plugin are settled, and kept reports
 * taken again, every ten minutes. The task list of disputes is the treasurer's.
 */
final class PaymentReportsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, and its taker of payment reports.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(KeptPaymentReports::class);
        $this->app->singleton(RefundOrders::class);
        $this->app->singleton(RefundOrderedByColumn::class);
        $this->app->singleton(RefundWorker::class);
        $this->app->singleton(RefundSettling::class);
        $this->app->singleton(Disputes::class);
        $this->app->singleton(DisputeNotesInclude::class);
        $this->app->singleton(PaymentReportTaker::class);
        $this->app->singleton(PaymentReports::class, PaymentReportTaker::class);
        $this->app->singleton(RefundedTerms::class);
        $this->app->singleton(RefundsUnderWay::class, RefundHolds::class);
        $this->app->singleton(AutomaticRefunds::class);
        $this->app->singleton(ProviderReferences::class);
        $this->app->singleton(DisputePathResolver::class);
        $this->app->singleton(DisputesTaskList::class);
        $this->app->singleton(ImportedPaymentsPlugins::class);
        $this->app->singleton(OwnCancelGiveBacks::class);
        $this->app->singleton(PayerOfDisputeHook::class);
        $this->app->singleton(PaymentOpenRefundOrdersInclude::class);
        $this->app->singleton(PaymentResources::class);
        $this->app->singleton(PaymentReportsReferenceHolder::class);
        $this->app->singleton(RefundHolds::class);
        $this->app->singleton(RefundOrderLinesInclude::class);
        $this->app->singleton(RefundOrderList::class);
        $this->app->singleton(RefundOrderPathResolver::class);
        $this->app->singleton(RefundReauthenticationWords::class);
        $this->app->singleton(RefundOrderRecordResource::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(Dispute::class, $recordNames->byReference(Dispute::class, 'charge_id', 'person_id'));
        $recordNames->addNamedBy(RefundOrder::class, $recordNames->withReference(RefundOrder::class, static fn (RefundOrder $order): string => LedgerAmounts::words(new Money($order->amount, $order->currency)), ' to ', 'person_id'));
        $recordNames->addThroughParent(DisputeEvent::class, DisputeNote::class, RefundOrderLine::class);
        foreach (PaymentReportsSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::Financials);
            if ($declaration->type === SettingType::Integer) {
                $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
            }
        }
        // Imported payments are refunded only through a payment plugin that can refund them, and its writers
        // take the lock of the plugins' states first (PAY-10, INT-15).
        $this->app->make(SettingChecks::class)->add(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, fn (string|int|bool|array $value): ?string => $this->app->make(ImportedPaymentsPlugins::class)->problem($value));
        $dependents = $this->app->make(PluginDependents::class);
        $dependents->choosingSetting(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, fn (string|int|bool|array $value): ?string => $this->app->make(ImportedPaymentsPlugins::class)->problem($value));
        // A plugin named to refund an import source's payments is not switched off under it.
        $dependents->add(function (InstalledPlugin $plugin): ?string {
            $sources = $plugin->manifest->capability === Capability::PaymentInterface ? $this->app->make(ImportedPaymentsPlugins::class)->sourcesNaming($plugin) : [];

            return $sources === [] ? null : implode(' ', array_map(static fn (string $source): string => "It refunds {$source}'s imported payments; choose another in Payment settings first.", $sources));
        });

        $paths = $this->app->make(PathRecords::class);
        $paths->register('refundOrderId', fn (): PathRecordResolver => $this->app->make(RefundOrderPathResolver::class));
        $paths->registerResource(RefundOrderRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(RefundOrderRecordResource::class));
        $paths->register('disputeId', fn (): PathRecordResolver => $this->app->make(DisputePathResolver::class));

        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::Disputes, 'Disputes', [TaskListKey::Disputes->startingRole()], fn (): TaskListReader => $this->app->make(DisputesTaskList::class)));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (DisputeNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->afterResolving(ReauthenticationWords::class, function (ReauthenticationWords $words): void {
            $words->describe('refundOrderId', fn (string $orderId, Caller $caller): ?string => $this->app->make(RefundReauthenticationWords::class)->words($orderId, $caller));
        });

        // A plugin with a refund confirmed and unsettled is not switched off under it (PAY-50, INT-15).
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            if ($plugin->manifest->capability !== Capability::PaymentInterface) {
                return null;
            }
            $refunds = $this->app->make(RefundSettling::class)->waitingAt($plugin);

            return $refunds === 0 ? null : "It has {$refunds} refunds not yet settled; disable it once they are settled.";
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PaymentReportsReferenceHolder::class));

        // The includes of a dispute's read and of an order's (API-25).
        $includes = $this->app->make(RecordIncludes::class);
        $includes->add(DisputeInclude::Notes, fn (): RecordInclude => $this->app->make(DisputeNotesInclude::class));
        $includes->add(PaymentInclude::OpenRefundOrders, fn (): RecordInclude => $this->app->make(PaymentOpenRefundOrdersInclude::class));
        $includes->add(RefundOrderInclude::Lines, fn (): RecordInclude => $this->app->make(RefundOrderLinesInclude::class));

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SettlePendingRefunds::class)->everyTenMinutes();
            $schedule->job(MatchKeptPaymentReports::class)->everyTenMinutes();
        });
    }
}
