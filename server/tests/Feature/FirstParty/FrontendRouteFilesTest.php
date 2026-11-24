<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Http\Middleware\FirstPartyOnly;
use App\Support\Api\ApiRouteFiles;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Tests\Support\FirstParty\FrontendSignIn\PassOnSample;

/**
 * A route file named `frontend…` is loaded under the first-party step (docs/design.md API-10, API-13),
 * so an operation written in one cannot lack it: such a route carries the step though it does not name
 * it, and a call with no key is refused there; a route of any other file does not carry it.
 */
final class FrontendRouteFilesTest extends FirstPartyTestCase
{
    public function test_an_operation_in_a_frontend_route_file_stands_behind_the_step_without_naming_it(): void
    {
        $folder = sys_get_temp_dir().'/routeFiles'.Str::random(12);
        mkdir($folder);
        $declarations = '[\\App\\Http\\Middleware\\CheckPermission::public(), \\App\\Http\\Middleware\\RateLimit::using(\\App\\Enums\\Catalogue\\RateLimitClass::SignIn), \\App\\Http\\Middleware\\CheckReauthentication::using(\\App\\Enums\\Catalogue\\Reauthentication::None), \\App\\Http\\Middleware\\CheckScope::none(), \\App\\Http\\Middleware\\DeclareRefusals::using(\\App\\Enums\\Catalogue\\RefusalCode::PermissionMissing)]';
        foreach (['frontendLoaded' => 'frontendLoadedPresses', 'loaded' => 'loadedPresses'] as $file => $path) {
            file_put_contents("{$folder}/{$file}.php", "<?php\n\ndeclare(strict_types=1);\n\n\\Illuminate\\Support\\Facades\\Route::post('/{$path}', \\".PassOnSample::class."::class)->middleware({$declarations});\n");
        }

        $this->app->make(ApiRouteFiles::class)->load($folder);
        $this->app->make('router')->getRoutes()->refreshNameLookups();

        $this->assertTrue(FirstPartyOnly::isDeclaredOn($this->routeAt('api/v1/frontendLoadedPresses')));
        $this->assertFalse(FirstPartyOnly::isDeclaredOn($this->routeAt('api/v1/loadedPresses')));
        $this->callOperation('POST', '/api/v1/frontendLoadedPresses')->assertStatus(403)->assertJsonPath('error.permission', 'system.signIn.pass');
        $this->callOperation('POST', '/api/v1/frontendLoadedPresses', headers: $this->frontend->headers())->assertStatus(200);
    }

    public function test_only_a_file_whose_name_begins_frontend_is_loaded_under_the_step(): void
    {
        $this->assertContains(FirstPartyOnly::class, ApiRouteFiles::middlewareOf('/routes/api/frontendSignIn.php'));
        $this->assertContains(FirstPartyOnly::class, ApiRouteFiles::middlewareOf('/routes/api/frontend.php'));
        $this->assertNotContains(FirstPartyOnly::class, ApiRouteFiles::middlewareOf('/routes/api/people.php'));
        $this->assertNotContains(FirstPartyOnly::class, ApiRouteFiles::middlewareOf('/routes/frontend/people.php'));
    }

    /**
     * The route registered at a path.
     *
     * @param  string  $uri  The path, as the route writes it.
     */
    private function routeAt(string $uri): Route
    {
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            if ($route->uri() === $uri) {
                return $route;
            }
        }
        $this->fail("No route is at {$uri}.");
    }
}
