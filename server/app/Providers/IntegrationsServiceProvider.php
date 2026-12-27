<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessRules;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\MailerFactory;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\OwnServiceHttp;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\Search\SearchSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\EnvironmentName;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Http\Resources\Plugins\PluginOwnSections;
use App\Http\Resources\Plugins\PluginResources;
use App\Jobs\Integrations\PurgePluginFaults;
use App\Jobs\Integrations\RenewPluginConnections;
use App\Models\Integrations\PluginRecord;
use App\Models\Integrations\PluginSetting;
use App\Models\Integrations\PluginStoreEntry;
use App\Services\Audit\AuditRecordNames;
use App\Services\Audit\WorkingStore;
use App\Services\Integrations\CheckedOwnServiceHttp;
use App\Services\Integrations\ChoiceMapEntryLists;
use App\Services\Integrations\LaravelMailerFactory;
use App\Services\Integrations\PaymentReportHandOver;
use App\Services\Integrations\PluginAccessRules;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginCellReferences;
use App\Services\Integrations\PluginClaims;
use App\Services\Integrations\PluginConnections;
use App\Services\Integrations\PluginDependents;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginIds;
use App\Services\Integrations\PluginListing;
use App\Services\Integrations\PluginLog;
use App\Services\Integrations\PluginPages;
use App\Services\Integrations\PluginPathResolver;
use App\Services\Integrations\PluginRecordResource;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginResumption;
use App\Services\Integrations\PluginSearchSource;
use App\Services\Integrations\PluginSecrets;
use App\Services\Integrations\PluginSectionPathResolver;
use App\Services\Integrations\PluginSettingValues;
use App\Services\Integrations\PluginStores;
use App\Services\Integrations\PluginsWaiting;
use App\Services\Integrations\RollbackProofWrites;
use App\Services\Integrations\SettingUrlCheck;
use App\Services\Integrations\UnfitPluginReports;
use App\Support\Api\CursorPager;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Database\DatabaseCopies;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\IncomingWebhookUrls;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\PickSettingValue;
use App\Support\Integrations\PlainSettingValue;
use App\Support\Integrations\RefusingDeliveryReports;
use App\Support\Integrations\RefusingPaymentReports;
use App\Support\Integrations\RefusingSubscriptionReports;
use App\Support\Notifications\RecordNames;
use App\Support\PublicIdGenerator;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The integrations part (`reference/pluginsAndHooks.md`, INT-1 to INT-6, INT-11 to INT-13, INT-15): the
 * plugin registry over the folders in `server/plugins` (and, on a developer's machine and on the
 * browser stage, the development plugins' folder), the guard every plugin call goes through, the
 * faults it records and their daily purge, the plugins' settings and secrets, what still depends on a
 * plugin, the one function that calls a service of the system's own, and the stand-ins for the core's
 * takers of what plugins report.
 */
final class IntegrationsServiceProvider extends ServiceProvider
{
    /**
     * The folder of the development plugins, read after `server/plugins` on a developer's machine and
     * by the browser stage, and nowhere else (INT-5, OPS-6): fakes that reach nothing
     * outside the machine, such as a message transport that writes each message to a folder and the
     * payment plugin whose test fields choose each outcome ({@see readsDevelopmentPlugins()}).
     */
    public const string DEVELOPMENT_PLUGINS = 'tests/Support/Integrations/DevelopmentPlugins';

    /** The database connection plugins' claims are written on, a copy of the default one. */
    public const string CLAIMS_CONNECTION = 'pluginClaims';

    /**
     * Whether a process reads the development plugins' folder: on a developer's machine, every process;
     * in the testing environment, only the processes of the browser stage, which are its server (a process
     * that serves requests, under PHP's built-in web server) and its queue worker, so the stage's specs pay
     * through the development payment plugin and are carried by its worker. A PHPUnit run is neither: it
     * serves no request and is no worker, even when a test drives one in its own process, so the suites
     * see the plugins they always saw. Production never reads it.
     *
     * @param  EnvironmentName  $environment  The environment.
     * @param  bool  $servesRequests  Whether the process serves requests rather than running in a console.
     * @param  bool  $isQueueWorker  Whether the process was started as a queue worker.
     */
    public static function readsDevelopmentPlugins(EnvironmentName $environment, bool $servesRequests, bool $isQueueWorker): bool
    {
        return match ($environment) {
            EnvironmentName::Local => true,
            EnvironmentName::Testing => $servesRequests || $isQueueWorker,
            EnvironmentName::Production => false,
        };
    }

    /**
     * Bind the part's services once, and the stand-in takers of delivery, payment and subscription reports
     * until the parts that take them bind their own.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PluginFolders::class, static function (Application $app): PluginFolders {
            $development = self::readsDevelopmentPlugins($app->make(RuntimeEnvironment::class)->name, ! $app->runningInConsole(), $app instanceof \Illuminate\Foundation\Application && $app->runningConsoleCommand('queue:work'))
                ? [$app->basePath(self::DEVELOPMENT_PLUGINS)]
                : [];

            return new PluginFolders([$app->basePath('plugins'), ...$development], $app->make(LoggerInterface::class), $development);
        });
        $this->app->singleton(PluginRegistry::class);
        $this->app->singleton(AccessRules::class, PluginAccessRules::class);
        // The registry keeps this for the life of a process, and a worker gets a new Context for each job.
        $this->app->singleton(PluginFaults::class, static fn (Application $app): PluginFaults => new PluginFaults(
            $app->make(WorkingStore::class),
            $app->make(RollbackProofWrites::class),
            $app->make(PublicIdGenerator::class),
            $app->make(ClockInterface::class),
            $app->make(CursorPager::class),
            static fn (): ContextRepository => $app->make(ContextRepository::class),
            $app->make(LoggerInterface::class),
        ));
        $this->app->singleton(PluginClaims::class, static function (Application $app): PluginClaims {
            if (config('cache.default') !== 'database') {
                $store = $app->make(CacheRepository::class)->getStore();
                if (! $store instanceof LockProvider) {
                    throw new \LogicException('The cache store takes no locks, so a plugin can claim nothing.');
                }

                return new PluginClaims($store);
            }
            // On the database store a claim is written on a connection of its own, outside the request's
            // transaction, so it stands at once for every process and a rollback does not undo it.
            $default = config('database.default');
            // A copy of the default connection, kept between requests in a pool of its own and named in pg_stat_activity (config/database.php).
            $copied = config('database.connections.'.(is_string($default) ? $default : ''));
            config(['database.connections.'.self::CLAIMS_CONNECTION => is_array($copied) ? DatabaseCopies::of($copied, self::CLAIMS_CONNECTION) : $copied]);
            $prefix = config('cache.prefix');

            return PluginClaims::onConnectionOfTheirOwn($app->make(ConnectionResolverInterface::class)->connection(self::CLAIMS_CONNECTION), is_string($prefix) ? $prefix : '');
        });
        $this->app->singleton(PluginDependents::class, static fn (Application $app): PluginDependents => new PluginDependents(
            static fn (): SettingsReader => $app->make(SettingsReader::class),
            static fn (): PluginRegistry => $app->make(PluginRegistry::class),
            static fn (): SettingChecks => $app->make(SettingChecks::class),
            static fn (): SettingDeclarations => $app->make(SettingDeclarations::class),
        ));
        $this->app->singleton(PluginResumption::class);
        $this->app->singleton(OwnServiceHttp::class, static function (Application $app): CheckedOwnServiceHttp {
            $named = config('app.own_services');

            return new CheckedOwnServiceHttp($app->make(Factory::class), $app->make(HostResolver::class), is_array($named) ? array_values(array_filter($named, is_string(...))) : []);
        });
        $this->app->singleton(MailerFactory::class, LaravelMailerFactory::class);
        $this->app->singleton(IncomingWebhookUrls::class, static fn (): IncomingWebhookUrls => new IncomingWebhookUrls((string) config('app.url')));
        if (! $this->app->bound(DeliveryReports::class)) {
            $this->app->singleton(DeliveryReports::class, RefusingDeliveryReports::class);
        }
        if (! $this->app->bound(PaymentReports::class)) {
            $this->app->singleton(PaymentReports::class, RefusingPaymentReports::class);
        }
        if (! $this->app->bound(SubscriptionReports::class)) {
            $this->app->singleton(SubscriptionReports::class, RefusingSubscriptionReports::class);
        }
        $this->app->singleton(LaravelMailerFactory::class);
        $this->app->singleton(PaymentReportHandOver::class);
        $this->app->singleton(PickSettingValue::class);
        $this->app->singleton(PlainSettingValue::class);
        $this->app->singleton(PluginAccessRules::class);
        $this->app->singleton(PluginAdministration::class);
        $this->app->singleton(PluginConnections::class);
        $this->app->singleton(ChoiceMapEntryLists::class);
        $this->app->singleton(PluginGuard::class);
        $this->app->singleton(PluginIds::class);
        $this->app->singleton(PluginLog::class);
        $this->app->singleton(PluginPathResolver::class);
        $this->app->singleton(PluginSectionPathResolver::class);
        $this->app->singleton(PluginPages::class);
        $this->app->singleton(PluginCellReferences::class);
        $this->app->singleton(PluginRecords::class);
        $this->app->singleton(PluginSearchSource::class);
        $this->app->singleton(PluginSecrets::class);
        $this->app->singleton(PluginSettingValues::class);
        $this->app->singleton(PluginStores::class);
        $this->app->singleton(PluginsWaiting::class);
        $this->app->singleton(RefusingDeliveryReports::class);
        $this->app->singleton(RefusingPaymentReports::class);
        $this->app->singleton(RefusingSubscriptionReports::class);
        $this->app->singleton(RollbackProofWrites::class);
        $this->app->singleton(SettingUrlCheck::class);
        $this->app->singleton(UnfitPluginReports::class);
        $this->app->singleton(PluginResources::class);
        $this->app->singleton(PluginOwnSections::class);
        $this->app->singleton(PluginListing::class);
        $this->app->singleton(PluginRecordResource::class);
    }

    /**
     * Declare the settings, each whole number with a floor of 1, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(PluginRecord::class, PluginSetting::class);
        $this->app->make(AuditRecordNames::class)->addNamedBy(PluginStoreEntry::class, function (array $entries): array {
            /** @var list<PluginStoreEntry> $entries */
            $plugins = $this->app->make(PluginRecords::class)->byId(array_map(static fn (PluginStoreEntry $entry): int => $entry->plugin_id, $entries));
            $names = [];
            foreach ($entries as $entry) {
                if (isset($plugins[$entry->plugin_id])) {
                    $names[$entry->public_id] = $plugins[$entry->plugin_id]->referenceName().': '.$entry->key;
                }
            }

            return $names;
        });
        $this->app->make(SearchSources::class)->add(SearchGroup::Plugins, fn (): SearchSource => $this->app->make(PluginSearchSource::class));

        // A notice to the board names a plugin by its name, with its id beside it (P10).
        $this->app->make(RecordNames::class)->add('pluginId', fn (string $id): ?string => $this->app->make(PluginRegistry::class)->find($id)?->name());
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (IntegrationSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }

        $paths = $this->app->make(PathRecords::class);
        $paths->register('pluginId', fn (): PathRecordResolver => $this->app->make(PluginPathResolver::class));
        $paths->register('sectionKey', fn (): PathRecordResolver => $this->app->make(PluginSectionPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('sectionKey', 'The key of a section of the plugin\'s page.', pattern: PluginSectionPathResolver::KEY_PATTERN, maxLength: PluginSectionPathResolver::KEY_MAX_LENGTH);
        $paths->registerResource(PluginRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(PluginRecordResource::class));
        // Added once every part has booted, so the settings' own store stays first in the list.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('pluginSecrets', fn (): PluginSecrets => $this->app->make(PluginSecrets::class));
        });

        $this->app->make(SchedulableJobs::class)->register(RenewPluginConnections::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgePluginFaults::class)->daily();
            $schedule->job(RenewPluginConnections::class)->name(RenewPluginConnections::key())->weekly();
        });
    }
}
