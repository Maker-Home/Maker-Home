<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Billing\RenewalHold;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\SettingGroup;
use App\Jobs\LegacySubscriptions\OpenLateLegacySubscriptionCases;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\LegacySubscriptions\AccountLegacySubscriptionsInclude;
use App\Services\LegacySubscriptions\HeldPaymentPathResolver;
use App\Services\LegacySubscriptions\HeldPaymentRecordResource;
use App\Services\LegacySubscriptions\HeldPayments;
use App\Services\LegacySubscriptions\HeldPaymentsTaskList;
use App\Services\LegacySubscriptions\LegacyShadowRows;
use App\Services\LegacySubscriptions\LegacySubscriptionChanges;
use App\Services\LegacySubscriptions\LegacySubscriptionComparison;
use App\Services\LegacySubscriptions\LegacySubscriptionEnds;
use App\Services\LegacySubscriptions\LegacySubscriptionHold;
use App\Services\LegacySubscriptions\LegacySubscriptionListing;
use App\Services\LegacySubscriptions\LegacySubscriptionPathResolver;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\LegacySubscriptions\LegacySubscriptionRecordResource;
use App\Services\LegacySubscriptions\LegacySubscriptionRefunds;
use App\Services\LegacySubscriptions\LegacySubscriptionReportTaker;
use App\Services\LegacySubscriptions\LegacySubscriptionResources;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\LegacySubscriptions\LegacySubscriptionsNotPaid;
use App\Services\LegacySubscriptions\LegacySubscriptionsReferenceHolder;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\PathRecords;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Stubs\RenewalHolds;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The legacy subscriptions part (PAY-52 to PAY-57, PAY-59): the subscriptions a payment company runs
 * itself for a membership, recorded here and never run here, what the company reports of them, and the
 * payments it reports that match no member.
 *
 * Its taker of subscription reports stands in place of the stand-in that takes none
 * ({@see SubscriptionReports}). A membership a subscription still pays for is held from being renewed
 * here ({@see RenewalHoldReason::LegacySubscription}). The held payments join the treasurer's task list
 * of unmatched payments. A payment that did not come is followed up daily, in the organization's time
 * zone (PAY-58).
 */
final class LegacySubscriptionsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, and its taker of subscription reports.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(LegacySubscriptions::class);
        $this->app->singleton(LegacySubscriptionPayments::class);
        $this->app->singleton(LegacySubscriptionRefunds::class);
        $this->app->singleton(LegacySubscriptionsNotPaid::class);
        $this->app->singleton(LegacySubscriptionEnds::class);
        $this->app->singleton(LegacyShadowRows::class);
        $this->app->singleton(LegacySubscriptionReportTaker::class);
        $this->app->singleton(SubscriptionReports::class, LegacySubscriptionReportTaker::class);
        $this->app->singleton(LegacySubscriptionResources::class);
        $this->app->singleton(LegacySubscriptionChanges::class);
        $this->app->singleton(AccountLegacySubscriptionsInclude::class);
        $this->app->singleton(LegacySubscriptionListing::class);
        $this->app->singleton(HeldPayments::class);
        $this->app->singleton(HeldPaymentPathResolver::class);
        $this->app->singleton(HeldPaymentsTaskList::class);
        $this->app->singleton(LegacySubscriptionComparison::class);
        $this->app->singleton(LegacySubscriptionHold::class);
        $this->app->singleton(LegacySubscriptionPathResolver::class);
        $this->app->singleton(LegacySubscriptionsReferenceHolder::class);
        $this->app->singleton(HeldPaymentRecordResource::class);
        $this->app->singleton(LegacySubscriptionRecordResource::class);
    }

    /**
     * Declare the settings with their check, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        // The subscriptions that pay for a payer, an include of the read of their account (API-25).
        $this->app->make(RecordIncludes::class)->add(AccountInclude::LegacySubscriptions, fn (): RecordInclude => $this->app->make(AccountLegacySubscriptionsInclude::class));
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(HeldPayment::class, AuditRecordNames::each(static fn (HeldPayment $payment): string => $payment->payment_reference));
        $recordNames->addNamedBy(LegacySubscription::class, AuditRecordNames::each(static fn (LegacySubscription $subscription): ?string => $subscription->provider_reference));
        $recordNames->addNamedBy(LegacySubscriptionReport::class, AuditRecordNames::each(static fn (LegacySubscriptionReport $report): string => $report->subscription_reference));
        foreach (LegacySubscriptionSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::Financials);
        }
        $this->app->make(SettingChecks::class)->add(LegacySubscriptionSettings::LATE_DAYS, SettingChecks::atLeast(1));

        $this->app->make(RenewalHolds::class)->add(RenewalHoldReason::LegacySubscription, fn (): RenewalHold => $this->app->make(LegacySubscriptionHold::class));
        $this->app->make(TaskListDeclarations::class)->addReader(TaskListKey::PaymentsWithNoMember, fn (): TaskListReader => $this->app->make(HeldPaymentsTaskList::class));
        $this->app->make(PathRecords::class)->register('legacySubscriptionId', fn (): PathRecordResolver => $this->app->make(LegacySubscriptionPathResolver::class));
        $this->app->make(PathRecords::class)->register('heldPaymentId', fn (): PathRecordResolver => $this->app->make(HeldPaymentPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(LegacySubscriptionRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(LegacySubscriptionRecordResource::class));
        $this->app->make(PathRecords::class)->registerResource(HeldPaymentRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(HeldPaymentRecordResource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(LegacySubscriptionsReferenceHolder::class));

        $this->app->make(SchedulableJobs::class)->register(OpenLateLegacySubscriptionCases::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(OpenLateLegacySubscriptionCases::class)->name(OpenLateLegacySubscriptionCases::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
