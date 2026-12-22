<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\Capability;
use App\Enums\SettingGroup;
use App\Jobs\Accounting\PostAccountingRecords;
use App\Services\Accounting\AccountingBalances;
use App\Services\Accounting\AccountingExport;
use App\Services\Accounting\AccountingFeedDifferences;
use App\Services\Accounting\AccountingPostingAnswers;
use App\Services\Accounting\AccountingPostingPathResolver;
use App\Services\Accounting\AccountingPostings;
use App\Services\Accounting\AccountingPostingsTaskList;
use App\Services\Accounting\AccountingRecords;
use App\Services\Integrations\PluginDependents;
use App\Support\Accounting\AccountingSettings;
use App\Support\Api\PathRecords;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The accounting export part (docs/design.md PAY-15): its services, its money settings, what holds an
 * accounting plugin on, the path's posting, the treasurer's task list of postings to mend, and its job, every
 * five minutes.
 */
final class AccountingServiceProvider extends ServiceProvider
{
    /**
     * Bind the stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AccountingBalances::class);
        $this->app->singleton(AccountingFeedDifferences::class);
        $this->app->singleton(AccountingPostingAnswers::class);
        $this->app->singleton(AccountingExport::class);
        $this->app->singleton(AccountingPostingPathResolver::class);
        $this->app->singleton(AccountingPostings::class);
        $this->app->singleton(AccountingPostingsTaskList::class);
        $this->app->singleton(AccountingRecords::class);
    }

    /**
     * Declare the settings and their checks, what depends on the plugin, the path's posting, the task list and the job.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (AccountingSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Financials);
        }
        $checks->add(AccountingSettings::FROM, static fn (string|int|bool|array $value): ?string => is_string($value) && AccountingSettings::isDayOrEmpty($value) ? null : 'A day written Y-m-d, or empty to post nothing.');
        $checks->add(AccountingSettings::PLUGIN, fn (string|int|bool|array $value): ?string => is_string($value) ? $this->app->make(AccountingExport::class)->settingProblem($value) : 'This is an accounting plugin\'s id, or empty.');

        $dependents = $this->app->make(PluginDependents::class);
        // The records are posted to the plugin the setting names (PAY-15, INT-15).
        $dependents->namedBySetting(AccountingSettings::PLUGIN, static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::AccountingExporterInterface, 'that the records of money are posted to');
        $dependents->choosingSetting(AccountingSettings::PLUGIN, PluginDependents::ofText(fn (string $value): ?string => $this->app->make(AccountingExport::class)->settingProblem($value)));
        // Its postings that wait or failed are posted there, so it is not switched off while one does.
        $dependents->add(function (InstalledPlugin $plugin): ?string {
            if ($plugin->manifest->capability !== Capability::AccountingExporterInterface || $plugin->recordId === null) {
                return null;
            }
            $unsettled = $this->app->make(AccountingPostings::class)->unsettledCount($plugin->recordId);

            return $unsettled === 0 ? null : "It has {$unsettled} postings that wait or failed; disable it once they are settled.";
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AccountingPostings::class));
        $this->app->make(PathRecords::class)->register('postingId', fn (): PathRecordResolver => $this->app->make(AccountingPostingPathResolver::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::AccountingPostings, 'Accounting postings', [TaskListKey::AccountingPostings->startingRole()], fn (): TaskListReader => $this->app->make(AccountingPostingsTaskList::class)));

        $this->app->make(SchedulableJobs::class)->register(PostAccountingRecords::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PostAccountingRecords::class)->name(PostAccountingRecords::key())->everyFiveMinutes();
        });
    }
}
