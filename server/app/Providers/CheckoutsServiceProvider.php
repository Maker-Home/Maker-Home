<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Integrations\Capability;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Jobs\Checkouts\SettleMethodCheckouts;
use App\Models\Checkouts\Checkout;
use App\Models\Checkouts\CheckoutLine;
use App\Models\Payments\Charge;
use App\Services\Audit\AuditRecordNames;
use App\Services\Checkouts\CheckoutCallers;
use App\Services\Checkouts\CheckoutEntries;
use App\Services\Checkouts\CheckoutEntryStore;
use App\Services\Checkouts\CheckoutOutcomes;
use App\Services\Checkouts\CheckoutPathResolver;
use App\Services\Checkouts\CheckoutReturnUrls;
use App\Services\Checkouts\Checkouts;
use App\Services\Checkouts\CheckoutsReferenceHolder;
use App\Services\Checkouts\MethodCheckouts;
use App\Services\Checkouts\MethodCheckoutWorker;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Services\Integrations\PluginDependents;
use App\Support\Api\PathRecords;
use App\Support\Checkouts\CheckoutPurposes;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Settings\ReencryptableStores;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The checkouts part (docs/design.md PAY-2, PAY-4, PAY-9, PAY-24, PAY-25, SEC-12; decisions 23 to 25 of the
 * plan): checkouts begun at a payment plugin and completed with the payer's entry, the charge each orders
 * through the charger, and the worker of a checkout that only saves a method.
 *
 * It binds the registry later parts add to: what follows a paid checkout by its purpose
 * ({@see CheckoutPurposes}). It registers what follows a charge of origin `checkout`
 * ({@see ChargeFollowUps}), resolves `checkoutId`, keeps a
 * plugin that has a checkout's saving not yet settled from being switched off, registers the payers'
 * entries waiting as a re-encryptable store, moves a merged person's checkouts to the person kept, and
 * schedules the job that hands back a saving that waits.
 */
final class CheckoutsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's registry.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CheckoutPurposes::class);
        $this->app->singleton(CheckoutCallers::class);
        $this->app->singleton(CheckoutEntries::class);
        $this->app->singleton(CheckoutEntryStore::class);
        $this->app->singleton(CheckoutOutcomes::class);
        $this->app->singleton(CheckoutPathResolver::class);
        $this->app->singleton(CheckoutReturnUrls::class);
        $this->app->singleton(Checkouts::class);
        $this->app->singleton(CheckoutsReferenceHolder::class);
        $this->app->singleton(MethodCheckoutWorker::class);
        $this->app->singleton(MethodCheckouts::class);
        $this->app->singleton(PaymentPluginOffers::class);
    }

    /**
     * Declare the path parameter, the follow-up, the dependents, the store of entries, the
     * holder of references to people and the settling job's schedule.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A checkout is named by its amount and its person.
        $recordNames->addNamedBy(Checkout::class, $recordNames->withReference(Checkout::class, static fn (Checkout $checkout): string => LedgerAmounts::words(new Money($checkout->amount, $checkout->currency)), ' for ', 'person_id'));
        $recordNames->addThroughParent(CheckoutLine::class);
        $this->app->make(PathRecords::class)->register('checkoutId', fn (): PathRecordResolver => $this->app->make(CheckoutPathResolver::class));

        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Checkout, function (Charge $charge): void {
            $this->app->make(CheckoutOutcomes::class)->charged($charge);
        });

        // A plugin that has a checkout's saving completed and not yet settled is not switched off under
        // it; its charges are the payments part's to count (INT-15, R150).
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            if ($plugin->manifest->capability !== Capability::PaymentInterface) {
                return null;
            }
            $waiting = $this->app->make(Checkouts::class)->savingWaitingAt($plugin);

            return $waiting === 0 ? null : "It has {$waiting} checkouts that save a payment method not yet settled; disable it once they are settled.";
        });

        // Added once every part has booted, so the settings' own store stays first in the list.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('checkoutEntries', fn (): CheckoutEntryStore => $this->app->make(CheckoutEntryStore::class));
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(CheckoutsReferenceHolder::class));

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SettleMethodCheckouts::class)->everyTenMinutes();
        });
    }
}
