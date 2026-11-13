<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\SettingType;
use App\Jobs\Backups\RunBackup;
use App\Jobs\Backups\TestRestore;
use App\Jobs\Backups\WatchBackups;
use App\Services\Backups\AuditTrailCopies;
use App\Services\Backups\BackupDestinations;
use App\Services\Backups\BackupKeySource;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRuns;
use App\Services\Backups\BackupStatus;
use App\Services\Backups\BackupWatch;
use App\Services\Backups\RestoreTester;
use App\Support\Backups\ApplicationFolders;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\PostgresTools;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The backups part (docs/design.md OPS-3, OPS-30, OPS-34 to OPS-36, AUD-6, D156, D180): the nightly
 * backup of the database and of the audit trail, encrypted with the backups' own key and handed to the
 * backup destination; the weekly restore test, some hours after a night's backup; and the hourly watch
 * that reports a stale backup.
 *
 * The key comes from `config/backups.php`, and so do the folders PostgreSQL's tools are looked for in.
 * A destination that writes files is told the application's own folders, the checkout and Laravel's
 * storage folder, so it can refuse one inside them. The three jobs are on the schedule here, and the
 * backup and the restore test are also jobs a person may schedule.
 */
final class BackupsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, with what each takes from the environment.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BackupKeySource::class, static function (): BackupKeySource {
            $key = config('backups.key');

            return new BackupKeySource(is_string($key) ? $key : null);
        });
        $this->app->singleton(PostgresTools::class, static function (): PostgresTools {
            $folders = config('backups.tool_folders');

            return new PostgresTools(is_array($folders) ? array_values(array_filter($folders, 'is_string')) : []);
        });
        $this->app->singleton(ApplicationFolders::class, static fn (): ApplicationFolders => new ApplicationFolders([dirname(base_path()), storage_path()]));
        $this->app->singleton(BackupRuns::class);
        $this->app->singleton(BackupDestinations::class);
        $this->app->singleton(AuditTrailCopies::class);
        $this->app->singleton(BackupMaker::class);
        $this->app->singleton(RestoreTester::class);
        $this->app->singleton(BackupStatus::class);
        $this->app->singleton(BackupWatch::class);
    }

    /**
     * Declare the settings, each whole number with a floor of 1, register the two jobs a person may
     * schedule, and put the three on the schedule.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (BackupSettings::declarations() as $declaration) {
            $settings->declare($declaration);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(RunBackup::class);
        $jobs->register(TestRestore::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(RunBackup::class)->name(RunBackup::key())->daily()->withoutOverlapping();
            $schedule->job(TestRestore::class)->name(TestRestore::key())->weeklyOn(0, '06:00')->withoutOverlapping();
            $schedule->job(WatchBackups::class)->name(WatchBackups::key())->hourly();
        });
    }
}
