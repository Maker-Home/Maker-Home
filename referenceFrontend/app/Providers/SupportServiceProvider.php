<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\RandomSource;
use App\Support\CarbonClock;
use App\Support\FrontendWiring;
use App\Support\SystemRandomSource;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * What belongs to no one part: the clock, the random source and the frontend's wiring from
 * `config/frontend.php`.
 */
final class SupportServiceProvider extends ServiceProvider
{
    /**
     * Bind the clock, the random source and the wiring.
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
    }
}
