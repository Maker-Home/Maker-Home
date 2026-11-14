<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * The two libraries of the second factor are building blocks and nothing more (docs/design.md D170,
 * OPS-18): neither Fortify nor the passkeys library adds a route, a service provider or a command, so no
 * page or address of theirs can be reached and the sign-in pages are the only place a factor is given.
 */
final class SecondFactorLibrariesTest extends TestCase
{
    /** The namespaces of the two libraries. */
    private const array LIBRARIES = ['Laravel\\Fortify\\', 'Laravel\\Passkeys\\'];

    public function test_no_route_points_into_either_library(): void
    {
        $actions = array_map(static fn (Route $route): string => $route->getActionName(), $this->app->make(Router::class)->getRoutes()->getRoutes());

        $this->assertNotSame([], $actions);
        $this->assertSame([], array_values(array_filter($actions, self::isTheirs(...))));
    }

    public function test_neither_librarys_service_provider_is_loaded_and_neither_adds_a_command(): void
    {
        $providers = array_keys($this->app->getLoadedProviders());
        $commands = array_map(static fn (object $command): string => $command::class, $this->app->make(Kernel::class)->all());

        $this->assertContains('App\\Providers\\SecondFactorServiceProvider', $providers);
        $this->assertSame([], array_values(array_filter($providers, self::isTheirs(...))));
        $this->assertSame([], array_values(array_filter($commands, self::isTheirs(...))));
    }

    /**
     * Whether a class or a route's action is in either library.
     *
     * @param  string  $name  The class, or the action as `Class@method`.
     */
    private static function isTheirs(string $name): bool
    {
        foreach (self::LIBRARIES as $library) {
            if (str_starts_with(ltrim($name, '\\'), $library)) {
                return true;
            }
        }

        return false;
    }
}
