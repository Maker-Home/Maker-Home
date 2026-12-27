<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\Scheduling\RunBuiltInJobCommand;
use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\NamedLock;
use App\Contracts\PathRecordResolver;
use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Notifications\Channel;
use App\Http\Controllers\System\SecurityContactFile;
use App\Http\Controllers\System\SpecificationPage;
use App\Http\Middleware\CheckKeyNetwork;
use App\Http\Middleware\IdentifyCaller;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\ResolveCallerAddress;
use App\Jobs\System\PostMissedAlerts;
use App\Jobs\System\PurgeExpiredCache;
use App\Jobs\System\PurgeLogEntries;
use App\Models\System\OrganizationLogo;
use App\Services\Audit\AuditRecordNames;
use App\Services\Audit\WorkingStore;
use App\Services\Files\StoredFiles;
use App\Services\InstructorPay\PersonEarningReader;
use App\Services\Integrations\PluginDependents;
use App\Services\Ledger\LedgerReader;
use App\Services\Notifications\MessageTransports;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Settings\SettingsStore;
use App\Services\System\ChannelAlerts;
use App\Services\System\ExpiredCacheEntries;
use App\Services\System\Health;
use App\Services\System\OrganizationLogoPathResolver;
use App\Services\System\OrganizationLogos;
use App\Services\System\PluginInterfaces;
use App\Services\System\PublicIdRewrite;
use App\Services\System\Specification;
use App\Services\System\StoredLog;
use App\Services\Tasks\Details\SystemFaults;
use App\Support\Api\CursorPager;
use App\Support\Api\PathRecords;
use App\Support\Database\DatabaseCopies;
use App\Support\Files\FilePurposes;
use App\Support\FrontendLinks;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\System\AlertHandler;
use App\Support\System\AttachAlert;
use App\Support\System\AttachStoredLog;
use App\Support\System\NamedConnectionResolver;
use App\Support\System\ShutdownSteps;
use App\Support\System\StoredLogHandler;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * The system part (OPS-4, OPS-9, API-9, LOG-4, LOG-6, SEC-31): what the organization calls itself and
 * its logo, the health address, the published specification and its page, the security contact at its
 * well-known address, and the stored log with its daily purge.
 *
 * The stored log is one more destination of the configured log channel, added as a tap on it, so the
 * channel and where it writes stay as the environment says (LOG-7). It writes on a connection of its
 * own, a copy of the default one's configuration, so its lines are kept whether or not the request's
 * transaction commits. The alert is another tap (LOG-5), added only in a web process and in the worker,
 * the scheduler and the process that runs a scheduled row, and never in a test run ({@see alerted()}): it
 * posts each error to the place the settings name. The transport alerts go by is checked against the
 * installed transports when it is set, and cannot be switched off while the setting names it. The one
 * function PHP runs as a process ends ({@see ShutdownSteps}) is registered once a process and never in a
 * test run, and calls each step there; this part's own come first: the default connection's
 * transaction, still open in a request stopped at its time limit or a job ended at its own, is rolled
 * back, so the alerts that wait for it are posted; then the alert lets go of what it holds.
 */
final class SystemServiceProvider extends ServiceProvider
{
    /** Where the specification's page is served. */
    public const string SPECIFICATION_PAGE = '/specification';

    /**
     * The artisan commands whose process carries the alert: the worker, the scheduler, and the process
     * of its own that runs a scheduled row, a migration's deferred steps or a built-in job.
     *
     * @var list<string>
     */
    public const array ALERTED_COMMANDS = ['queue:work', 'schedule:work', 'schedule:run', RunScheduledJobCommand::NAME, RunBuiltInJobCommand::NAME];

    /**
     * Whether a process carries the alert: a web process and an unattended command do, a person's command
     * and a test run never.
     *
     * @param  bool  $testRun  Whether this is a test run.
     * @param  ?string  $command  The artisan command the process runs; null for a web process.
     */
    public static function alerted(bool $testRun, ?string $command): bool
    {
        return ! $testRun && ($command === null || in_array($command, self::ALERTED_COMMANDS, true));
    }

    /**
     * Add the stored log's connection, its tap and the alert's on the configured channel, and bind the
     * part's services.
     */
    #[\Override]
    public function register(): void
    {
        $default = config('database.default');
        // A copy of the default connection, kept between requests in a pool of its own and named in pg_stat_activity (config/database.php).
        $copied = config('database.connections.'.(is_string($default) ? $default : ''));
        config(['database.connections.'.StoredLog::CONNECTION => is_array($copied) ? DatabaseCopies::of($copied, StoredLog::CONNECTION) : $copied]);
        $channel = config('logging.default');
        if (is_string($channel)) {
            $taps = config("logging.channels.{$channel}.tap");
            $alerted = self::alerted($this->app->runningUnitTests(), $this->app->runningInConsole() ? (string) new ArgvInput()->getFirstArgument() : null);
            config(["logging.channels.{$channel}.tap" => [...(is_array($taps) ? $taps : []), AttachStoredLog::class, ...($alerted ? [AttachAlert::class] : [])]]);
        }
        $this->app->singleton(Alerts::class, ChannelAlerts::class);
        // The one reader of the frontend's address, which every link to a page of the frontend is made from.
        $this->app->singleton(FrontendLinks::class);
        $this->app->singleton(PublicIdRewrite::class);
        $this->app->singleton(ShutdownSteps::class, static function (Application $app): ShutdownSteps {
            $steps = new ShutdownSteps;
            $steps->add(static function () use ($app): void {
                $connection = $app->make(ConnectionResolverInterface::class)->connection();
                if ($connection->transactionLevel() > 0) {
                    $connection->rollBack(0);
                }
            });
            $steps->add(static function () use ($app): void {
                if ($app->resolved(AlertHandler::class)) {
                    $app->make(AlertHandler::class)->shutDown();
                }
            });

            return $steps;
        });
        if (! $this->app->runningUnitTests()) {
            $app = $this->app;
            register_shutdown_function(static function () use ($app): void {
                $app->make(ShutdownSteps::class)->run();
            });
        }
        $cachePrefix = config('cache.prefix');
        $cachePrefix = is_string($cachePrefix) ? $cachePrefix : '';
        $this->app->singleton(AlertHandler::class, static fn (Application $app): AlertHandler => new AlertHandler(
            static fn (): SettingsReader => $app->make(SettingsReader::class),
            static fn (): Alerts => $app->make(Alerts::class),
            // On the database store the guard is written on the stored log's own connection, outside the
            // request's transaction, so a transaction that failed or rolls back neither stops nor undoes it.
            static fn (): Cache => config('cache.default') === 'database'
                ? new Repository(new DatabaseStore($app->make(ConnectionResolverInterface::class)->connection(StoredLog::CONNECTION), 'cache', $cachePrefix))
                : $app->make(Cache::class),
            $app->make(ClockInterface::class),
            static fn (): LoggerInterface => $app->make(LoggerInterface::class),
            $app->environment('production'),
            $app->basePath(),
            // A line logged inside the request's transaction is posted once it has ended: after a failed
            // statement it is aborted, and where alerts go cannot be read on it. A try run again keeps it.
            static function (\Closure $post) use ($app): void {
                $app->make(AfterTransactions::class)->runAfterEnd($post);
            },
        ));

        // Makes the file store only when a file is asked for, so a part that takes it as it is made never
        // makes the store early.
        $this->app->singleton(OrganizationLogos::class, static fn (Application $app): OrganizationLogos => new OrganizationLogos(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(NamedLock::class),
        ));

        $this->app->singleton(StoredLog::class, static fn (Application $app): StoredLog => new StoredLog(
            new WorkingStore(new NamedConnectionResolver($app->make(ConnectionResolverInterface::class), StoredLog::CONNECTION)),
            $app->make(WorkingStore::class),
            $app->make(CursorPager::class),
            $app->make(ClockInterface::class),
            $app->make(PublicIdGenerator::class),
        ));
        $this->app->singleton(StoredLogHandler::class, static fn (Application $app): StoredLogHandler => new StoredLogHandler(
            static fn (): SettingsReader => $app->make(SettingsReader::class),
            static fn (): StoredLog => $app->make(StoredLog::class),
            $app->make(ClockInterface::class),
            static fn (): LoggerInterface => $app->make(LoggerInterface::class),
        ));
        $this->app->singleton(AttachAlert::class);
        $this->app->singleton(AttachStoredLog::class);
        $this->app->singleton(ChannelAlerts::class);
        $this->app->singleton(ExpiredCacheEntries::class);
        $this->app->singleton(Health::class);
        $this->app->singleton(OrganizationLogoPathResolver::class);
        $this->app->singleton(Specification::class);
        $this->app->singleton(PluginInterfaces::class, static fn (Application $app): PluginInterfaces => new PluginInterfaces(dirname($app->basePath())));
    }

    /**
     * Whether a value of the organization's currency would change it while money is on file: it is another
     * than the currency in force, stored or its starting value, and the ledger or instructor pay holds a line.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value sent, or the default it would go back to.
     */
    private function currencyChanges(string|int|bool|array $value): bool
    {
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(SystemSettings::ORGANIZATION_CURRENCY);
        if ($declaration === null || $store->storedValue($declaration) === $value) {
            return false;
        }

        // Unlocked against a ledger write: the first line and a change of currency at the same instant, by two admins, is no case an organization meets.
        return $this->app->make(LedgerReader::class)->holdsAnyLine() || $this->app->make(PersonEarningReader::class)->holdsAnyLine();
    }

    /**
     * Declare the settings with their checks, serve the specification's page and the security contact,
     * and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(OrganizationLogo::class, AuditRecordNames::each(static fn (OrganizationLogo $logo): string => $logo->width.' × '.$logo->height));
        $this->app->make(PathRecords::class)->register('organizationLogoId', fn (): PathRecordResolver => $this->app->make(OrganizationLogoPathResolver::class));
        $this->app->make(FilePurposes::class)->declare(OrganizationLogos::purpose());
        $declarations = $this->app->make(SettingDeclarations::class);
        foreach (SystemSettings::declarations() as $declaration) {
            $declarations->declare($declaration, SystemSettings::groupOf($declaration->name));
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SystemSettings::checks() as $name => $check) {
            $checks->add($name, match ($name) {
                SystemSettings::ALERT_TRANSPORT => fn (string|int|bool|array $value): ?string => $check($value) ?? (is_string($value) ? $this->app->make(MessageTransports::class)->settingProblem($value, Channel::ChatChannel) : null),
                // A line keeps the currency it was made in, so the organization's is fixed once money is on file.
                SystemSettings::ORGANIZATION_CURRENCY => fn (string|int|bool|array $value): ?string => $check($value) ?? ($this->currencyChanges($value) ? SystemSettings::CURRENCY_FIXED : null),
                default => $check,
            });
        }
        // Alerts go by the transport the setting names, so it cannot be disabled while the setting names it (INT-15).
        $this->app->make(PluginDependents::class)->add(fn (InstalledPlugin $plugin): ?string => $this->app->make(SettingsReader::class)->storedText(SystemSettings::ALERT_TRANSPORT) === $plugin->id->value
            ? 'Alerts are posted at it; change the setting '.SystemSettings::ALERT_TRANSPORT.' first.' : null);
        $this->app->make(PluginDependents::class)->choosingSetting(SystemSettings::ALERT_TRANSPORT, PluginDependents::ofText(fn (string $value): ?string => $this->app->make(MessageTransports::class)->settingProblem($value, Channel::ChatChannel)));

        // Outside the api group, so each is given the steps a public operation has before its work: who
        // calls, from where (a blocked address is refused), and the public reading rate limit.
        Route::get(self::SPECIFICATION_PAGE, SpecificationPage::class)->middleware([
            IdentifyCaller::class,
            ResolveCallerAddress::class,
            CheckKeyNetwork::class,
            RateLimit::using(RateLimitClass::PublicReading),
        ]);
        Route::get(SecurityContactFile::URL, SecurityContactFile::class)->middleware([
            IdentifyCaller::class,
            ResolveCallerAddress::class,
            CheckKeyNetwork::class,
            RateLimit::using(RateLimitClass::PublicReading),
        ]);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeLogEntries::class)->daily();
            $schedule->job(PurgeExpiredCache::class)->hourly();
            $schedule->job(PostMissedAlerts::class)->everyMinute();
        });

        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::SystemFaults, 'System faults', [TaskListKey::SystemFaults->startingRole()], fn (): TaskListReader => $this->app->make(SystemFaults::class), resolvable: true));
    }
}
