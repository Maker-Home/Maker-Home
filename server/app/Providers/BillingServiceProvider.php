<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Services\Billing\BillingDays;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The billing part (docs/design.md PAY-33, PAY-29, PAY-38, PAY-43): each account's billing day, read
 * and written by {@see BillingDays} alone. The arithmetic every billing package reads, a billing day's
 * rule, a term and proration, is pure and under `App\Support\Billing`, so it needs no binding.
 *
 * It binds the service and registers it as the part's holder of references to people, so a merge moves
 * a person's billing days to the person kept (MEM-14).
 */
final class BillingServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's service.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BillingDays::class);
    }

    /**
     * Register the part's holder of references to people.
     */
    public function boot(): void
    {
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(BillingDays::class));
    }
}
