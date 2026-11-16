<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\Mailers;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\OwnServiceHttp;
use App\Contracts\PathRecordResolver;
use App\Contracts\Search\SearchSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\EnvironmentName;
use App\Enums\SettingType;
use App\Jobs\Integrations\PurgePluginFaults;
use App\Services\Integrations\CheckedOwnServiceHttp;
use App\Services\Integrations\LaravelMailers;
use App\Services\Integrations\PluginClaims;
use App\Services\Integrations\PluginDependents;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginPathResolver;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginResumption;
use App\Services\Integrations\PluginSearchSource;
use App\Services\Integrations\PluginSecrets;
use App\Support\Api\PathRecords;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevLivePlugins;
use App\Support\Integrations\IncomingWebhookAddresses;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\RefusingDeliveryReports;
use App\Support\Integrations\RefusingPaymentReports;
use App\Support\Integrations\RefusingSubscriptionReports;
use App\Support\Notifications\RecordNames;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * The integrations part (docs/design.md section 6.1, INT-1 to INT-6, INT-11 to INT-13, INT-15): the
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
     * by the browser stage, and nowhere else (docs/design.md INT-5, OPS-6): fakes that reach nothing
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
     * Bind the registry and the folders it reads, the lists of what depends on a plugin and of what
     * goes on once it is handed out again, the mailers a plugin may build, the calls to the services the
     * environment names as the system's own, and the stand-in takers of
     * delivery reports, payment reports and subscription reports until the parts that take them bind
     * their own.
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
        // The plugins this one development machine is allowed to use with their real outside systems,
        // which the configuration gives on a development site alone (D279).
        $this->app->singleton(DevLivePlugins::class, static function (Application $app): DevLivePlugins {
            $names = $app->make(ConfigRepository::class)->get('app.development.live_plugins');

            return new DevLivePlugins(is_array($names) ? array_values(array_filter($names, is_string(...))) : []);
        });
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
            config(['database.connections.'.self::CLAIMS_CONNECTION => config('database.connections.'.(is_string($default) ? $default : ''))]);
            $prefix = config('cache.prefix');

            return PluginClaims::onConnectionOfTheirOwn($app->make(ConnectionResolverInterface::class)->connection(self::CLAIMS_CONNECTION), is_string($prefix) ? $prefix : '');
        });
        $this->app->singleton(PluginDependents::class, static fn (Application $app): PluginDependents => new PluginDependents(
            static fn (): SettingsReader => $app->make(SettingsReader::class),
            static fn (): PluginRegistry => $app->make(PluginRegistry::class),
            static fn (): SettingChecks => $app->make(SettingChecks::class),
        ));
        $this->app->singleton(PluginResumption::class);
        $this->app->singleton(OwnServiceHttp::class, static function (Application $app): CheckedOwnServiceHttp {
            $named = config('app.own_services');

            return new CheckedOwnServiceHttp($app->make(Factory::class), $app->make(HostResolver::class), is_array($named) ? array_values(array_filter($named, is_string(...))) : []);
        });
        $this->app->singleton(Mailers::class, LaravelMailers::class);
        $this->app->singleton(IncomingWebhookAddresses::class, static fn (): IncomingWebhookAddresses => new IncomingWebhookAddresses((string) config('app.url')));
        if (! $this->app->bound(DeliveryReports::class)) {
            $this->app->singleton(DeliveryReports::class, RefusingDeliveryReports::class);
        }
        if (! $this->app->bound(PaymentReports::class)) {
            $this->app->singleton(PaymentReports::class, RefusingPaymentReports::class);
        }
        if (! $this->app->bound(SubscriptionReports::class)) {
            $this->app->singleton(SubscriptionReports::class, RefusingSubscriptionReports::class);
        }
    }

    /**
     * Declare the settings, each whole number with a floor of 1, resolve `pluginId`, register the
     * secrets' re-encryptable store, and schedule the purge of the faults.
     */
    public function boot(): void
    {
        $this->app->make(SearchSources::class)->add(SearchGroup::Plugins, fn (): SearchSource => $this->app->make(PluginSearchSource::class));

        // A notice to the board names a plugin by its name, with its id beside it (D127).
        $this->app->make(RecordNames::class)->add('pluginId', fn (string $id): ?string => $this->app->make(PluginRegistry::class)->find($id)?->name());
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (IntegrationSettings::declarations() as $declaration) {
            $settings->declare($declaration);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }

        $this->app->make(PathRecords::class)->register('pluginId', fn (): PathRecordResolver => $this->app->make(PluginPathResolver::class));
        // Added once every part has booted, so the settings' own store stays first in the list.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('pluginSecrets', fn (): PluginSecrets => $this->app->make(PluginSecrets::class));
        });

        // The scheduler starts with the site, once, so its start is when the log is told which plugins this
        // machine is allowed to use with their real outside systems (R676).
        if ($this->app instanceof \Illuminate\Foundation\Application && $this->app->runningConsoleCommand('schedule:work')) {
            $this->app->booted(function (): void {
                $this->app->make(PluginRegistry::class)->warnOfMachineExceptions();
            });
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgePluginFaults::class)->daily();
        });
    }
}
