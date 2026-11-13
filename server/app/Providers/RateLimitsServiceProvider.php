<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\CallerAddress;
use App\Contracts\PathRecordResolver;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SettingType;
use App\Jobs\RateLimits\PurgeSecurityEvents;
use App\Services\RateLimits\BlockedAddresses;
use App\Services\RateLimits\BlockedAddressPathResolver;
use App\Services\RateLimits\SecurityEvents;
use App\Services\RateLimits\SourceLimiter;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\Api\PathRecords;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The rate limits part (docs/design.md SEC-7, SEC-28, SEC-54, SEC-55, SEC-63): the one caller-address
 * function, a named limiter for every rate limit class, the limit on refused credentials, the blocked
 * addresses, the security events and their daily purge, and the settings that give every number.
 */
final class RateLimitsServiceProvider extends ServiceProvider
{
    /**
     * Bind the caller-address function, the limit on refused credentials and the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BlockedAddresses::class);
        $this->app->singleton(SecurityEvents::class);
        $this->app->singleton(SourceLimiter::class);
        $this->app->singleton(RefusedCredentialLimit::class, SourceLimiter::class);
        $this->app->singleton(CallerAddress::class, TrustedCallerAddress::class);
    }

    /**
     * Declare the settings, each whole number with a floor of 1, resolve `blockedAddressId`, give every class its limiter, and schedule the
     * purge of the security events.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (RateLimitSettings::declarations() as $declaration) {
            $settings->declare($declaration);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }

        $this->app->make(PathRecords::class)->register('blockedAddressId', fn (): PathRecordResolver => $this->app->make(BlockedAddressPathResolver::class));

        foreach (RateLimitClass::cases() as $class) {
            RateLimiter::for($class->value, fn (Request $request): RefusalResponse|Unlimited => $this->app->make(SourceLimiter::class)->limit($class, $request));
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeSecurityEvents::class)->daily();
        });
    }
}
