<?php

declare(strict_types=1);

namespace Tests\Unit\Stage;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * The browser stage's fixture address exists in the testing environment and in no other, whatever `--env`
 * says.
 */
final class StageRouteTest extends TestCase
{
    public function test_the_fixture_address_exists_in_the_testing_environment(): void
    {
        $routes = $this->routesIn('testing');
        $this->assertContains('stage/fixtures/{fixture}/{method}', $routes);
        $this->assertContains('stage/clientReturns/{name}', $routes);
    }

    public function test_in_the_local_and_production_environments_the_fixture_address_does_not_exist_at_all(): void
    {
        foreach (['local', 'production'] as $environment) {
            $routes = $this->routesIn($environment);
            $this->assertContains('api/v1/health', $routes, $environment);
            $this->assertSame([], preg_grep('#^stage/#', $routes), $environment);
        }
    }

    public function test_laravels_env_option_cannot_register_the_stage_routes_in_production(): void
    {
        $routes = $this->routesIn('production', ['--env=testing']);

        $this->assertContains('api/v1/health', $routes);
        $this->assertSame([], preg_grep('#^stage/#', $routes));
    }

    /**
     * The address of every route the server registers when it boots in an environment, as artisan lists
     * them.
     *
     * @param  string  $environment  The environment's name, as MH_ENVIRONMENT gives it.
     * @param  list<string>  $options  More options for artisan, such as Laravel's own `--env`.
     * @return list<string>
     *
     * @throws \RuntimeException When the server did not boot.
     */
    private function routesIn(string $environment, array $options = []): array
    {
        $listed = Process::path(base_path())
            ->env(['MH_ENVIRONMENT' => $environment, 'MH_ENCRYPTION_KEY' => '1:'.bin2hex(random_bytes(32)), 'MH_BACKUP_KEY' => '1:'.bin2hex(random_bytes(32))])
            ->run([PHP_BINARY, 'artisan', 'route:list', '--json', ...$options]);
        if (! $listed->successful()) {
            throw new \RuntimeException("The server did not boot in {$environment}: ".$listed->errorOutput().$listed->output());
        }

        /** @var list<array{uri: string}> $routes */
        $routes = json_decode($listed->output(), true, flags: JSON_THROW_ON_ERROR);

        return array_column($routes, 'uri');
    }
}
