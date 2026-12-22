<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Ledger\CreditHolds;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Pricing\ClaimingOrderType;
use App\Enums\SettingGroup;
use App\Jobs\Purchases\PurgePurchaseDetails;
use App\Models\Checkouts\Checkout;
use App\Models\Purchases\Purchase;
use App\Models\Purchases\PurchaseLine;
use App\Models\Purchases\PurchaseMade;
use App\Services\Audit\AuditRecordNames;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchaseCheckouts;
use App\Services\Purchases\PurchaseCreditColumn;
use App\Services\Purchases\PurchaseCreditHolds;
use App\Services\Purchases\PurchaseCredits;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Services\Purchases\PurchasePathResolver;
use App\Services\Purchases\PurchasePlacing;
use App\Services\Purchases\PurchasePrices;
use App\Services\Purchases\PurchaseRecordResource;
use App\Services\Purchases\PurchaseRefunds;
use App\Services\Purchases\Purchases;
use App\Services\Purchases\PurchasesReferenceHolder;
use App\Services\Purchases\SignInGrantingPurchases;
use App\Support\Api\PathRecords;
use App\Support\Checkouts\CheckoutPurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Purchases\PurchasesSettings;
use App\Support\Purchases\PurchaseTypes;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The purchases part (docs/design.md PAY-2, SEC-13, AGR-2): what a person buys before an invoice exists,
 * its operations, and its placing when its charge succeeds or when it has nothing to pay.
 *
 * It binds the registry the parts that sell a type add to ({@see PurchaseTypes}). It declares its
 * settings, resolves `purchaseId`, registers what follows a paid checkout of a purchase
 * ({@see CheckoutPurposes}), registers what was typed as a re-encryptable store, moves a merged person's
 * purchases to the person kept, answers whether a purchase that claimed a discount code is still live
 * ({@see ClaimingOrders}), and schedules the purge of what was typed for purchases left behind.
 */
final class PurchasesServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's registry, and what its open purchases hold of their buyers' credit, which the ledger's
     * reader asks ({@see CreditHolds}).
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PurchaseTypes::class);
        $this->app->singleton(PurchaseCreditColumn::class);
        $this->app->singleton(CreditHolds::class, PurchaseCreditHolds::class);
        $this->app->singleton(PurchaseCallers::class);
        $this->app->singleton(PurchaseCheckouts::class);
        $this->app->singleton(PurchaseCreditHolds::class);
        $this->app->singleton(PurchaseCredits::class);
        $this->app->singleton(PurchaseDetailsStore::class);
        $this->app->singleton(PurchasePathResolver::class);
        $this->app->singleton(PurchasePlacing::class);
        $this->app->singleton(PurchasePrices::class);
        $this->app->singleton(PurchaseRefunds::class);
        $this->app->singleton(Purchases::class);
        $this->app->singleton(PurchasesReferenceHolder::class);
        $this->app->singleton(SignInGrantingPurchases::class);
    }

    /**
     * Declare the settings, the path parameter, what follows a paid checkout, the store of
     * what was typed, the holder of references to people, the answer for a purchase's claims of codes and
     * the purge's schedule.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A purchase is named by what it is for and its buyer.
        $recordNames->addNamedBy(Purchase::class, $recordNames->withReference(Purchase::class, static fn (Purchase $purchase): string => $purchase->subject_name, ' for ', 'buyer_person_id'));
        $recordNames->addThroughParent(PurchaseLine::class, PurchaseMade::class);
        foreach (PurchasesSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::Financials);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }

        $this->app->make(PathRecords::class)->register('purchaseId', fn (): PathRecordResolver => $this->app->make(PurchasePathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(PurchaseRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(PurchaseRecordResource::class));

        $this->app->make(CheckoutPurposes::class)->add(CheckoutPurpose::Purchase, function (Checkout $checkout): void {
            $this->app->make(PurchasePlacing::class)->afterPaid($checkout);
        });

        // Added once every part has booted, so the settings' own store stays first in the list.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('purchaseDetails', fn (): PurchaseDetailsStore => $this->app->make(PurchaseDetailsStore::class));
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PurchasesReferenceHolder::class));

        $this->app->make(ClaimingOrders::class)->register(ClaimingOrderType::Purchase, fn (array $references): array => $this->app->make(Purchases::class)->claimsCounting($references), claimsAgain: true);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgePurchaseDetails::class)->hourly();
        });
    }
}
