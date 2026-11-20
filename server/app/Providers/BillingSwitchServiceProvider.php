<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\OneOff\BringRecurringItemsCommand;
use App\Contracts\People\PersonRecords;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Services\BillingSwitch\BillerSwitches;
use App\Services\BillingSwitch\BillerSwitchList;
use App\Services\BillingSwitch\BillerSwitchReadiness;
use App\Services\BillingSwitch\BroughtRecurringItems;
use App\Services\BillingSwitch\SourceOutOfStepQueue;
use App\Services\BillingSwitch\SourceStandings;
use App\Services\Items\Items;
use App\Services\Items\ItemUnits;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\People\PersonRecordService;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The billing switch part (docs/design.md MIG-14, MIG-16, MIG-17): the list of the move off the import
 * source, the one decider of whether a membership can be switched to this system now, and the step that
 * switches one or hands it back. It asks the import part for what the source says, and names no source.
 * While the source's roll is still read, it decides what the source should show of each membership this
 * system bills, and declares the queue of those the source shows otherwise (MIG-42).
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
        $this->app->singleton(BroughtRecurringItems::class);
        // Made at their first use, not when artisan lists its commands: a machine with no master key yet
        // must still list them and generate one.
        $lazy = [PersonRecords::class => PersonRecordService::class, Items::class => Items::class, ItemUnits::class => ItemUnits::class, RecurringItemReader::class => RecurringItemReader::class, RecurringItems::class => RecurringItems::class, BroughtRecurringItems::class => BroughtRecurringItems::class];
        foreach ($lazy as $needed => $service) {
            $this->app->when(BringRecurringItemsCommand::class)->needs($needed)->give(static fn (Application $app): object => (new \ReflectionClass($service))
                ->newLazyProxy(static fn (): object => $app->make($needed)));
        }
    }

    /**
     * Declare the queue of memberships out of step with the source.
     */
    public function boot(): void
    {
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::SourceOutOfStep, 'Out of step with the source', [QueueKey::SourceOutOfStep->startingRole()], fn (): QueueReader => $this->app->make(SourceOutOfStepQueue::class)));
    }
}
