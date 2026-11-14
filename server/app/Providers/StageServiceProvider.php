<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\EnvironmentName;
use App\Support\Stage\FixtureCaller;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The browser stage's part on the server (docs/codingStandards.md, Browser tests): the fixture address and
 * the stand-in for a client's return address, which exist in the testing environment and nowhere else. In
 * the local and production environments their routes are never registered, so there is nothing to answer
 * at their addresses but not found.
 */
final class StageServiceProvider extends ServiceProvider
{
    /**
     * Bind the fixture caller, which makes each fixture through the container.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(FixtureCaller::class, static fn (Application $app): FixtureCaller => new FixtureCaller(
            static fn (string $className): object => $app->make($className),
        ));
    }

    /**
     * Register the stage's addresses, in the testing environment only.
     */
    public function boot(): void
    {
        if ($this->app->environment() === EnvironmentName::Testing->value) {
            $this->loadRoutesFrom(dirname(__DIR__, 2).'/routes/stage/fixtures.php');
        }
    }
}
