<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Contracts\Stubs\StubBinding;
use App\Services\Stubs\PlanOnRecordTermPlans;
use App\Support\Stubs\DueItemSources;
use App\Support\Stubs\NoGraceExtensions;
use App\Support\Stubs\PausedCheckoutGuard;
use App\Support\Stubs\RefusingDonationOffers;
use App\Support\Stubs\RefusingPriceQuotes;
use App\Support\Stubs\RefusingRecoveryCaseRepository;
use App\Support\Stubs\RefusingSinglePurposeLinkRepository;
use App\Support\Stubs\RenewalHolds;
use App\Support\Stubs\RuleCalls;
use App\Support\Stubs\SinglePurposeLinkTypes;
use App\Support\Stubs\StubBindingsMade;
use App\Support\Stubs\WaitingStubs;
use Illuminate\Support\ServiceProvider;

/**
 * The contracts that later parts fulfil, each bound to its stub so that the application is whole without
 * them, and the registries that parts add to at boot.
 *
 * Each default is bound with `singletonIf()`, and the part that fulfils a contract binds its own class with
 * `singleton()` in its own service provider's `register()`. Service providers are registered in name order,
 * and either order gives the fulfilling class: `singleton()` replaces a default bound before it, and
 * `singletonIf()` leaves a class bound before it alone. Nothing is bound in `boot()`, and no part that
 * only asks a contract binds it. The registries are singletons, so each part's entry, added in its own
 * `boot()`, is there for every caller.
 *
 * Every default carries the mark {@see StubBinding}, and a default that guards refuses: so `mh stubs
 * waiting` names a contract whose part never bound its own, and nothing is let through meanwhile. Each
 * default the container makes is noted in {@see StubBindingsMade}, so one a wrapper holds is named too.
 * The defaults of the reports a plugin's call carries are bound by the integrations part, and carry the
 * mark as these do.
 */
final class StubsServiceProvider extends ServiceProvider
{
    /**
     * Bind each contract's stub and the registries.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singletonIf(CheckoutGuard::class, PausedCheckoutGuard::class);
        $this->app->singletonIf(SinglePurposeLinkRepository::class, RefusingSinglePurposeLinkRepository::class);
        $this->app->singletonIf(PriceQuotes::class, RefusingPriceQuotes::class);
        $this->app->singletonIf(RecoveryCaseRepository::class, RefusingRecoveryCaseRepository::class);
        $this->app->singletonIf(GraceExtensions::class, NoGraceExtensions::class);
        $this->app->singletonIf(TermPlans::class, PlanOnRecordTermPlans::class);
        $this->app->singletonIf(DonationOffers::class, RefusingDonationOffers::class);
        $this->app->singleton(DueItemSources::class);
        $this->app->singleton(RenewalHolds::class);
        $this->app->singleton(SinglePurposeLinkTypes::class);
        $this->app->singleton(StubBindingsMade::class);
        // Whatever a default is made for, the contract it answers or a class that wraps it, it is noted.
        $this->app->afterResolving(StubBinding::class, function (StubBinding $default): void {
            $this->app->make(StubBindingsMade::class)->note($default);
        });
        $this->app->singleton(NoGraceExtensions::class);
        $this->app->singleton(PausedCheckoutGuard::class);
        $this->app->singleton(PlanOnRecordTermPlans::class);
        $this->app->singleton(RefusingDonationOffers::class);
        $this->app->singleton(RefusingPriceQuotes::class);
        $this->app->singleton(RefusingRecoveryCaseRepository::class);
        $this->app->singleton(RefusingSinglePurposeLinkRepository::class);
        $this->app->singleton(RuleCalls::class);
        $this->app->singleton(WaitingStubs::class);
    }
}
