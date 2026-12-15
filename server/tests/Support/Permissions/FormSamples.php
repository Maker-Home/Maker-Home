<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Routes and tags for the tests of the forms by which a route declares its permission: a frame of a few tags,
 * each in its area, and routes registered on a router of the test's own, each with a controller filed under its
 * tag. A controller is named by its class alone; nothing calls it.
 */
final class FormSamples
{
    /** The folder every sample controller is named under, by its tag. */
    public const string CONTROLLERS = 'App\\Http\\Controllers\\Api\\';

    /**
     * A frame of the sample tags: tools and areas in access, people in members, sessions in sessions, hooks in system.
     */
    public static function frame(): ContractFrame
    {
        return new ContractFrame([
            'people' => ['area' => Area::Members, 'title' => 'People', 'description' => 'People.'],
            'events' => ['area' => Area::Events, 'title' => 'Events', 'description' => 'Events.'],
            'tools' => ['area' => Area::Access, 'title' => 'Tools', 'description' => 'Tools.'],
            'areas' => ['area' => Area::Access, 'title' => 'Areas', 'description' => 'Areas.'],
            'hooks' => ['area' => Area::System, 'title' => 'Webhooks', 'description' => 'Webhooks.'],
        ]);
    }

    /**
     * A router of the test's own, with no route yet.
     */
    public static function router(): Router
    {
        return new Router(new Dispatcher);
    }

    /**
     * Register one route on a router, its permission's declaration first and the other three after it.
     *
     * @param  Router  $router  The router.
     * @param  string  $method  The method.
     * @param  string  $path  The path after `/api/v1`.
     * @param  string  $controller  The controller, as `<Tag>\<OperationId>` under the operations' folder.
     * @param  list<string>  $declarations  The permission's declaration, and any other beside it; a public one lists
     *                                      no scope.
     */
    public static function add(Router $router, string $method, string $path, string $controller, array $declarations): Route
    {
        return $router->addRoute([$method], 'api/v1'.$path, ['uses' => self::CONTROLLERS.$controller.'@__invoke'])->middleware([
            OperationDeclarations::GROUP,
            ...$declarations,
            RateLimit::using(RateLimitClass::Admin),
            CheckReauthentication::using(Reauthentication::None),
            in_array(CheckPermission::public(), $declarations, true) ? CheckScope::none() : CheckScope::using(TokenScope::Everything),
        ]);
    }
}
