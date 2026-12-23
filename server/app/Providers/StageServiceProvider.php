<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\EnvironmentName;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Stage\FixtureCaller;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The browser stage's part on the server (docs/codingStandards.md, Browser tests): the fixture address and
 * the stage's client return page, which exist in the testing environment and nowhere else.
 *
 * In the local and production environments their routes are never registered, so there is nothing to
 * answer at their addresses but not found. The environment is the one `MH_ENVIRONMENT` names, read through
 * {@see RuntimeEnvironment}, and never Laravel's own, which a console process takes from `--env` first:
 * so `route:cache --env=testing` on a production host writes neither route into the cache the web server
 * serves. Each controller asks the same again, so a route registered by any other way still refuses.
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
     *
     * @param  RuntimeEnvironment  $environment  The environment `MH_ENVIRONMENT` names.
     */
    public function boot(RuntimeEnvironment $environment): void
    {
        if ($environment->name === EnvironmentName::Testing) {
            $this->loadRoutesFrom(dirname(__DIR__, 2).'/routes/stage/fixtures.php');
        }
    }
}
