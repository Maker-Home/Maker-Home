<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\BillingSwitch\BillerSwitches;
use App\Services\BillingSwitch\BillerSwitchList;
use App\Services\BillingSwitch\BillerSwitchReadiness;
use App\Services\BillingSwitch\SourceStandings;
use Illuminate\Support\ServiceProvider;

/**
 * The billing switch part (docs/design.md MIG-14, MIG-16, MIG-17): the list of the move off the import
 * source, the one decider of whether a membership can be switched to this system now, and the step that
 * switches one or hands it back. It asks the import part for what the source says, and names no source.
 */
final class BillingSwitchServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, each made once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SourceStandings::class);
        $this->app->singleton(BillerSwitchReadiness::class);
        $this->app->singleton(BillerSwitchList::class);
        $this->app->singleton(BillerSwitches::class);
    }
}
