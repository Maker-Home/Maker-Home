<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\Mailers;
use App\Contracts\PathRecordResolver;
use App\Contracts\SettingsReader;
use App\Enums\EnvironmentName;
use App\Enums\SettingType;
use App\Jobs\Integrations\PurgeProviderFaults;
use App\Services\Integrations\LaravelMailers;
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
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * The integrations part (docs/design.md section 6.1, INT-1 to INT-6, INT-11 to INT-13, INT-15): the
 * provider registry over the folders in `server/providers` (and, on a developer's machine, the
 * development providers' folder), the guard every provider call goes through, the faults it records and
 * their daily purge, the providers' settings and secrets, and what still depends on a provider.
 */
final class IntegrationsServiceProvider extends ServiceProvider
{
    /**
     * The folder of the development providers, read after `server/providers` on a developer's machine and
     * nowhere else (docs/design.md INT-5, OPS-6): fakes that reach nothing outside the machine, such as a
     * message transport that writes each message to a folder.
     */
    public const string DEVELOPMENT_PROVIDERS = 'tests/Support/Integrations/DevelopmentProviders';

    /**
     * Bind the registry and the folders it reads, the lists of what depends on a provider and of what
     * goes on once it is handed out again, the mailers a provider may build, and the stand-in taker of
     * delivery reports until the messages part binds its own.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ProviderFolders::class, static function (Application $app): ProviderFolders {
            $development = $app->make(RuntimeEnvironment::class)->name === EnvironmentName::Local ? [$app->basePath(self::DEVELOPMENT_PROVIDERS)] : [];

            return new ProviderFolders([$app->basePath('providers'), ...$development], $app->make(LoggerInterface::class), $development);
        });
        $this->app->singleton(ProviderRegistry::class);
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
    }

    /**
     * Declare the settings, each whole number with a floor of 1, resolve `providerId`, register the
     * secrets' re-encryptable store, and schedule the purge of the faults.
     */
    public function boot(): void
    {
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
