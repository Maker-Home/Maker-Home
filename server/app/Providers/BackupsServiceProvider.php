<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\EnvironmentName;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Jobs\Backups\RunBackup;
use App\Jobs\Backups\TestRestore;
use App\Jobs\Backups\WatchBackups;
use App\Services\Backups\AuditTrailCopies;
use App\Services\Backups\BackupDecrypter;
use App\Services\Backups\BackupDestinations;
use App\Services\Backups\BackupKeySource;
use App\Services\Backups\BackupLibrary;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRestorer;
use App\Services\Backups\BackupRuns;
use App\Services\Backups\BackupStatus;
use App\Services\Backups\BackupWatch;
use App\Services\Backups\BackupWork;
use App\Services\Backups\EarlierVersion;
use App\Services\Backups\RestoreTester;
use App\Services\Backups\TemporaryRoom;
use App\Services\Integrations\PluginDependents;
use App\Support\Backups\ApplicationFolders;
use App\Support\Backups\BackupKeyRules;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\CheckoutVersion;
use App\Support\Backups\PostgresTools;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * The backups part (docs/design.md OPS-3, OPS-30, OPS-34 to OPS-36, AUD-6, D156, D180): the nightly
 * backup of the database and of the audit trail, encrypted with the backups' own key and handed to the
 * backup destination; the weekly restore test, some hours after a night's backup; and the hourly watch
 * that reports a stale backup.
 *
 * The keys come from `config/backups.php`, and so do the folders PostgreSQL's tools are looked for in.
 * A process does not start on backup keys that protect nothing ({@see BackupKeyRules}): outside
 * development without `MH_BACKUP_KEY` or on the development key, and anywhere on a backup key that is a
 * master key or retired keys that are not in their form. The commands that run on a machine with no key
 * yet are the exception, as they are for the master key. A destination that writes files is told the
 * application's own folders, the checkout and Laravel's storage folder, so it can refuse one inside them.
 * The three jobs are on the schedule here, and the backup and the restore test are also jobs a person may
 * schedule; two of them never run at once because each holds the backup work's lock (`BackupWork`), which
 * ends with its process, not because the schedule keeps them apart.
 */
final class BackupsServiceProvider extends ServiceProvider
{
    /** The commands that run without the backups' key, as without the master key. Null is artisan alone. */
    private const array KEYLESS_COMMANDS = ['mh:config:generate-key', 'list', 'help', 'package:discover', null];

    /** The command whose standard output is a decrypted backup. */
    public const string DECRYPT_COMMAND = 'mh:backup:decrypt';

    /** The log channel that writes to standard output (config/logging.php). */
    private const string STANDARD_OUTPUT_CHANNEL = 'stdout';

    /**
     * Bind the part's services, with what each takes from the environment.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BackupKeySource::class, static function (): BackupKeySource {
            $key = config('backups.key');
            $previous = config('backups.previous_keys');

            return new BackupKeySource(is_string($key) ? $key : null, is_string($previous) ? $previous : null);
        });
        $this->app->singleton(PostgresTools::class, static function (): PostgresTools {
            $folders = config('backups.tool_folders');

            return new PostgresTools(is_array($folders) ? array_values(array_filter($folders, 'is_string')) : []);
        });
        $this->app->singleton(ApplicationFolders::class, static fn (): ApplicationFolders => new ApplicationFolders([dirname(base_path()), storage_path()]));
        $this->app->singleton(CheckoutVersion::class, static fn (): CheckoutVersion => new CheckoutVersion(dirname(base_path())));
        $this->app->singleton(BackupRuns::class);
        $this->app->singleton(BackupWork::class);
        $this->app->singleton(BackupLibrary::class);
        $this->app->singleton(BackupRestorer::class);
        $this->app->singleton(BackupDecrypter::class);
        $this->app->singleton(BackupDestinations::class);
        $this->app->singleton(AuditTrailCopies::class);
        $this->app->singleton(BackupMaker::class);
        $this->app->singleton(RestoreTester::class);
        $this->app->singleton(BackupStatus::class);
        $this->app->singleton(BackupWatch::class);
        $this->app->singleton(EarlierVersion::class);
        $this->app->singleton(TemporaryRoom::class);
    }

    /**
     * Send the log of `mh backup decrypt` to the error stream where the log goes to standard output, which
     * is where the decrypted backup goes; refuse backup keys that protect nothing, declare the settings,
     * each whole number with a floor of 1, register the two jobs a person may schedule, and put the three
     * on the schedule.
     *
     * @throws \RuntimeException When the backup keys are refused.
     */
    public function boot(): void
    {
        if ($this->app->runningConsoleCommand(self::DECRYPT_COMMAND) && config('logging.default') === self::STANDARD_OUTPUT_CHANNEL) {
            // The decrypted backup is this command's standard output, so its log goes to the error stream.
            config(['logging.channels.'.self::STANDARD_OUTPUT_CHANNEL.'.handler_with.stream' => 'php://stderr']);
            Log::forgetChannel(self::STANDARD_OUTPUT_CHANNEL);
        }
        if (! $this->app->runningConsoleCommand(self::KEYLESS_COMMANDS)) {
            // Once every part has booted, so a master key the server refuses is the reason it gives first.
            $this->app->booted(function (): void {
                $this->refuseUnfitBackupKeys();
            });
        }

        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (BackupSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }

        // Every backup to come goes to the destination the setting chooses, new work it takes on (INT-15, R213).
        $this->app->make(PluginDependents::class)->add(fn (InstalledPlugin $plugin): ?string => $this->app->make(BackupDestinations::class)->dependsOn($plugin)
            ? 'Backups go to it; name another destination in the setting '.BackupSettings::DESTINATION.' first.'
            : null);
        // The setting names only a destination in use, so no backup stops with nothing saying so (INT-15).
        $checks->add(BackupSettings::DESTINATION, fn (string|int|bool|array $value): ?string => is_string($value) ? $this->app->make(BackupDestinations::class)->settingProblem($value) : 'This is a backup destination\'s name, or empty.');
        $this->app->make(PluginDependents::class)->choosingSetting(BackupSettings::DESTINATION, PluginDependents::ofText(fn (string $value): ?string => $this->app->make(BackupDestinations::class)->settingProblem($value)));

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(RunBackup::class);
        $jobs->register(TestRestore::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(RunBackup::class)->name(RunBackup::key())->daily();
            $schedule->job(TestRestore::class)->name(TestRestore::key())->weeklyOn(0, '06:00');
            $schedule->job(WatchBackups::class)->name(WatchBackups::key())->hourly();
        });
    }

    /**
     * Stop when the backup keys this process was given protect nothing, saying why (OPS-30, SEC-4).
     *
     * @throws \RuntimeException When they do.
     */
    public function refuseUnfitBackupKeys(): void
    {
        $environment = config('app.env');
        $text = static fn (string $key): ?string => is_string($value = config($key)) ? $value : null;
        $problem = BackupKeyRules::problemAtStart(
            EnvironmentName::fromVariable(is_string($environment) ? $environment : null)->isDevelopment(),
            $text('backups.key'),
            $text('backups.previous_keys'),
            $text('app.keyring.master_key'),
            $text('app.keyring.retired_master_keys'),
        );
        if ($problem !== null) {
            throw new \RuntimeException($problem);
        }
    }
}
