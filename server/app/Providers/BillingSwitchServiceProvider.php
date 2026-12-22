<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\OneOff\BringRecurringItemsCommand;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\PersonRepository;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SettingGroup;
use App\Jobs\BillingSwitch\SwitchReadyMemberships;
use App\Jobs\BillingSwitch\WriteSourceRoll;
use App\Services\BillingSwitch\AutomaticBillerSwitches;
use App\Services\BillingSwitch\BillerSwitches;
use App\Services\BillingSwitch\BillerSwitchList;
use App\Services\BillingSwitch\BillerSwitchReadiness;
use App\Services\BillingSwitch\BillerSwitchRecordResource;
use App\Services\BillingSwitch\BroughtRecurringItems;
use App\Services\BillingSwitch\SourceOutOfStepTaskList;
use App\Services\BillingSwitch\SourceRoll;
use App\Services\BillingSwitch\SourceRollWriteLog;
use App\Services\BillingSwitch\SourceRollWrites;
use App\Services\BillingSwitch\SourceStatuses;
use App\Services\Items\Items;
use App\Services\Items\ItemUnits;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\People\PersonRecordService;
use App\Support\Api\PathRecords;
use App\Support\BillingSwitch\BillingSwitchSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The billing switch part (docs/design.md MIG-14, MIG-16, MIG-17): the list of the move off the import
 * source, the one decider of whether a membership can be switched to this system now, and the step that
 * switches one or hands it back. It asks the import part for what the source says, and names no source.
 * While the source's roll is still read, it decides what the source should show of each membership this
 * system bills, declares the task list of those the source shows otherwise, and writes the source's roll to
 * match each hour, in production alone (MIG-42). Once an admin turns it on, it switches each ready membership
 * to this system each hour, in production alone (MIG-16).
 */
final class BillingSwitchServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, each made once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SourceStatuses::class);
        $this->app->singleton(BillerSwitchReadiness::class);
        $this->app->singleton(BillerSwitchList::class);
        $this->app->singleton(BillerSwitches::class);
        $this->app->singleton(BroughtRecurringItems::class);
        // Made at their first use, not when artisan lists its commands: a machine with no master key yet
        // must still list them and generate one.
        $lazy = [PersonRepository::class => PersonRecordService::class, Items::class => Items::class, ItemUnits::class => ItemUnits::class, RecurringItemReader::class => RecurringItemReader::class, RecurringItems::class => RecurringItems::class, BroughtRecurringItems::class => BroughtRecurringItems::class];
        foreach ($lazy as $needed => $service) {
            $this->app->when(BringRecurringItemsCommand::class)->needs($needed)->give(static fn (Application $app): object => (new \ReflectionClass($service))
                ->newLazyProxy(static fn (): object => $app->make($needed)));
        }
        $this->app->singleton(SourceRollWriteLog::class);
        $this->app->singleton(BillerSwitchRecordResource::class);
        $this->app->singleton(SourceOutOfStepTaskList::class);
        $this->app->singleton(SourceRoll::class);
        $this->app->singleton(AutomaticBillerSwitches::class);
        $this->app->singleton(SourceRollWrites::class);
    }

    /**
     * Declare the task list of memberships out of step with the source, the holder of what the write of the
     * roll did for each person, the answer of a membership's switch row that a switch's `If-Match` is
     * compared with, the settings that turn writing and the automatic switch on, and the jobs that write the
     * source's roll and switch the ready memberships, each hourly, the second at half past.
     */
    public function boot(): void
    {
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::SourceOutOfStep, 'Out of step with the source', [TaskListKey::SourceOutOfStep->startingRole()], fn (): TaskListReader => $this->app->make(SourceOutOfStepTaskList::class)));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SourceRollWriteLog::class));
        $this->app->make(PathRecords::class)->registerResource(BillerSwitchRecordResource::NAME, fn (): PathRecordResource => $this->app->make(BillerSwitchRecordResource::class));
        foreach (BillingSwitchSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::Financials);
        }
        $this->app->make(SchedulableJobs::class)->register(WriteSourceRoll::class);
        $this->app->make(SchedulableJobs::class)->register(SwitchReadyMemberships::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(WriteSourceRoll::class)->name(WriteSourceRoll::key())->hourly();
            // At minute 30, apart from the roll's write at minute 00; a write still running then ends that hour's run.
            $schedule->job(SwitchReadyMemberships::class)->name(SwitchReadyMemberships::key())->hourlyAt(30);
        });
    }
}
