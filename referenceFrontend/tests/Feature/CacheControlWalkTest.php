<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\MarkCacheControl;
use App\Support\SignIn\TokenGrant;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemorySignInStore;
use Tests\TestCase;

/**
 * Every route of the web group, walked (docs/design.md SEC-62): whatever its controller says of how its
 * answer may be kept, an answer of the admin area is never stored, and an answer to a signed-in person or
 * to a session that holds what a person typed is never without `private` or `no-store` and never public.
 * The admin area is told by the route's name, so a route under /admin that is not named `admin.*` fails
 * here.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class CacheControlWalkTest extends TestCase
{
    /**
     * What a controller may have set, from nothing to public for a year.
     *
     * @var list<string>
     */
    private const array SET_BY_CONTROLLERS = ['', 'public, max-age=31536000, immutable', 'max-age=60, public', 'max-age=60', 'no-cache', 'private, max-age=31536000, immutable', 'no-store'];

    public function test_no_answer_to_a_signed_in_person_or_a_personal_session_is_ever_without_private_or_no_store(): void
    {
        $signedIn = new MarkCacheControl(new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600)), new Repository(new Dispatcher));
        $context = new Repository(new Dispatcher);
        $context->addHidden(MarkCacheControl::HELD_PERSONAL, true);
        $personal = new MarkCacheControl(new MemorySignInStore, $context);
        $walked = 0;

        foreach ($this->webRoutes() as $route) {
            $admin = str_starts_with($route->uri(), 'admin');
            $this->assertSame($admin, $route->named(MarkCacheControl::ADMIN_ROUTES), "The route {$route->uri()} is named for its area.");
            foreach ([$signedIn, $personal] as $mark) {
                foreach (self::SET_BY_CONTROLLERS as $set) {
                    $request = Request::create('/walked');
                    $request->setRouteResolver(static fn (): Route => $route);
                    $headers = $mark->handle($request, static fn (): Response => new Response('answer', 200, $set === '' ? [] : ['Cache-Control' => $set]))->headers;

                    $this->assertFalse($headers->hasCacheControlDirective('public'), "{$route->uri()} given '{$set}' is never public.");
                    if ($admin) {
                        $this->assertTrue($headers->hasCacheControlDirective('no-store'), "{$route->uri()} given '{$set}' is never stored.");
                    } else {
                        $this->assertTrue($headers->hasCacheControlDirective('private') || $headers->hasCacheControlDirective('no-store'), "{$route->uri()} given '{$set}' is private.");
                    }
                }
            }
            $walked++;
        }

        $this->assertGreaterThan(100, $walked, 'Every route of the web group is walked.');
    }

    /**
     * The routes that pass the web group's steps.
     *
     * @return list<Route>
     */
    private function webRoutes(): array
    {
        $router = $this->app->make(Router::class);
        $routes = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (in_array('web', $route->middleware(), true) && ! in_array('web', $route->excludedMiddleware(), true)) {
                $routes[] = $route;
            }
        }

        return $routes;
    }
}
