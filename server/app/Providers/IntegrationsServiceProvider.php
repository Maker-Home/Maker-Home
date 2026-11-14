<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\Mailers;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\PathRecordResolver;
use App\Contracts\SettingsReader;
use App\Enums\EnvironmentName;
use App\Enums\SettingType;
use App\Jobs\Integrations\PurgeProviderFaults;
use App\Services\Integrations\LaravelMailers;
use App\Services\Integrations\ProviderClaims;
use App\Services\Integrations\ProviderDependents;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderPathResolver;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\ProviderResumption;
use App\Services\Integrations\ProviderSecrets;
use App\Support\Api\PathRecords;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\IncomingWebhookAddresses;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\RefusingDeliveryReports;
use App\Support\Integrations\RefusingPaymentReports;
use App\Support\Integrations\RefusingSubscriptionReports;
use App\Support\Notifications\RecordNames;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * The integrations part (docs/design.md section 6.1, INT-1 to INT-6, INT-11 to INT-13, INT-15): the
 * provider registry over the folders in `server/providers` (and, on a developer's machine and on the
 * browser stage, the development providers' folder), the guard every provider call goes through, the
 * faults it records and their daily purge, the providers' settings and secrets, what still depends on a
 * provider, and the stand-ins for the core's takers of what providers report.
 */
final class IntegrationsServiceProvider extends ServiceProvider
{
    /**
     * The folder of the development providers, read after `server/providers` on a developer's machine and
     * by the browser stage, and nowhere else (docs/design.md INT-5, OPS-6): fakes that reach nothing
     * outside the machine, such as a message transport that writes each message to a folder and the
     * payment provider whose test fields choose each outcome ({@see readsDevelopmentProviders()}).
     */
    public const string DEVELOPMENT_PROVIDERS = 'tests/Support/Integrations/DevelopmentProviders';

    /** The database connection providers' claims are written on, a copy of the default one. */
    public const string CLAIMS_CONNECTION = 'providerClaims';

    /**
     * Whether a process reads the development providers' folder: on a developer's machine, every process;
     * in the testing environment, only the processes of the browser stage, which are its server (a process
     * that serves requests, under PHP's built-in web server) and its queue worker, so the stage's specs pay
     * through the development payment provider and are carried by its worker. A PHPUnit run is neither: it
     * serves no request and is no worker, even when a test drives one in its own process, so the suites
     * see the providers they always saw. Production never reads it.
     *
     * @param  EnvironmentName  $environment  The environment.
     * @param  bool  $servesRequests  Whether the process serves requests rather than running in a console.
     * @param  bool  $isQueueWorker  Whether the process was started as a queue worker.
     */
    public static function readsDevelopmentProviders(EnvironmentName $environment, bool $servesRequests, bool $isQueueWorker): bool
    {
        return match ($environment) {
            EnvironmentName::Local => true,
            EnvironmentName::Testing => $servesRequests || $isQueueWorker,
            EnvironmentName::Production => false,
        };
    }

    /**
     * Bind the registry and the folders it reads, the lists of what depends on a provider and of what
     * goes on once it is handed out again, the mailers a provider may build, and the stand-in takers of
     * delivery reports, payment reports and subscription reports until the parts that take them bind
     * their own.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ProviderFolders::class, static function (Application $app): ProviderFolders {
            $development = self::readsDevelopmentProviders($app->make(RuntimeEnvironment::class)->name, ! $app->runningInConsole(), $app instanceof \Illuminate\Foundation\Application && $app->runningConsoleCommand('queue:work'))
                ? [$app->basePath(self::DEVELOPMENT_PROVIDERS)]
                : [];

            return new ProviderFolders([$app->basePath('providers'), ...$development], $app->make(LoggerInterface::class), $development);
        });
        $this->app->singleton(ProviderRegistry::class);
        $this->app->singleton(ProviderClaims::class, static function (Application $app): ProviderClaims {
            if (config('cache.default') !== 'database') {
                $store = $app->make(CacheRepository::class)->getStore();
                if (! $store instanceof LockProvider) {
                    throw new \LogicException('The cache store takes no locks, so a provider can claim nothing.');
                }

                return new ProviderClaims($store);
            }
            // On the database store a claim is written on a connection of its own, outside the request's
            // transaction, so it stands at once for every process and a rollback does not undo it.
            $default = config('database.default');
            config(['database.connections.'.self::CLAIMS_CONNECTION => config('database.connections.'.(is_string($default) ? $default : ''))]);
            $prefix = config('cache.prefix');

            return ProviderClaims::onConnectionOfTheirOwn($app->make(ConnectionResolverInterface::class)->connection(self::CLAIMS_CONNECTION), is_string($prefix) ? $prefix : '');
        });
        $this->app->singleton(ProviderDependents::class, static fn (Application $app): ProviderDependents => new ProviderDependents(
            static fn (): SettingsReader => $app->make(SettingsReader::class),
            static fn (): ProviderRegistry => $app->make(ProviderRegistry::class),
        ));
        $this->app->singleton(ProviderResumption::class);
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
     * Declare the settings, each whole number with a floor of 1, resolve `providerId`, register the
     * secrets' re-encryptable store, and schedule the purge of the faults.
     */
    public function boot(): void
    {
        // A notice to the board names a provider by its name, with its id beside it (D127).
        $this->app->make(RecordNames::class)->add('providerId', fn (string $id): ?string => $this->app->make(ProviderRegistry::class)->find($id)?->name());
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (IntegrationSettings::declarations() as $declaration) {
            $settings->declare($declaration);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }

        $this->app->make(PathRecords::class)->register('providerId', fn (): PathRecordResolver => $this->app->make(ProviderPathResolver::class));
        // Added once every part has booted, so the settings' own store stays first in the list.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('providerSecrets', fn (): ProviderSecrets => $this->app->make(ProviderSecrets::class));
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeProviderFaults::class)->daily();
        });
    }
}
