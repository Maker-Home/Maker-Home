<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Billing\RenewalHold;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Ledger\RenewalHoldReason;
use App\Services\LegacySubscriptions\HeldPaymentsQueue;
use App\Services\LegacySubscriptions\LegacySubscriptionHold;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\LegacySubscriptions\LegacySubscriptionReportTaker;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\LegacySubscriptions\LegacySubscriptionsReferenceHolder;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclarations;
use App\Support\Seams\RenewalHolds;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The legacy subscriptions part (docs/design.md section 8.8, PAY-52 to PAY-57, PAY-59): the subscriptions
 * a payment company runs itself for a membership, recorded here and never run here, what the company
 * reports of them, and the payments it reports that match no member.
 *
 * It binds its taker of subscription reports in place of the stand-in that takes none
 * ({@see SubscriptionReports}); registers the hold that keeps a membership a subscription still pays for
 * from being renewed here ({@see RenewalHoldReason::LegacySubscription}); adds the held payments to the
 * treasurer's queue of unmatched payments; declares its three settings; and moves a merged person's
 * references.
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
        $this->app->singleton(LegacySubscriptionReportTaker::class);
        $this->app->singleton(SubscriptionReports::class, LegacySubscriptionReportTaker::class);
    }

    /**
     * Declare the settings, register the hold, the queue's reader and the holder of references to people.
     */
    public function boot(): void
    {
        foreach (LegacySubscriptionSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(LegacySubscriptionSettings::LATE_DAYS, SettingChecks::atLeast(1));

        $this->app->make(RenewalHolds::class)->add(RenewalHoldReason::LegacySubscription, fn (): RenewalHold => $this->app->make(LegacySubscriptionHold::class));
        $this->app->make(QueueDeclarations::class)->addReader(QueueKey::PaymentsWithNoMember, fn (): QueueReader => $this->app->make(HeldPaymentsQueue::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(LegacySubscriptionsReferenceHolder::class));
    }
}
