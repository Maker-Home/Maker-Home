<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\RandomSource;
use App\Enums\EnvironmentName;
use App\Support\CarbonClock;
use App\Support\FrontendWiring;
use App\Support\SystemRandomSource;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * What belongs to no one part: the clock, the random source, the frontend's wiring from
 * `config/frontend.php` and the environment it runs in, as `config/app.php` read it.
 */
final class SupportServiceProvider extends ServiceProvider
{
    /**
     * Bind the clock, the random source, the wiring and the environment.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ClockInterface::class, CarbonClock::class);
        $this->app->singleton(RandomSource::class, SystemRandomSource::class);
        $this->app->singleton(FrontendWiring::class, static function (): FrontendWiring {
            /** @var array<string, mixed> $configuration */
            $configuration = config('frontend', []);

            return FrontendWiring::fromConfiguration($configuration);
        });
        $this->app->singleton(EnvironmentName::class, static function (): EnvironmentName {
            $environment = config('app.env');

            return EnvironmentName::fromVariable(is_string($environment) ? $environment : null);
        });
    }
}
