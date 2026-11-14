<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Walks the API's route files as the application loads them, and says what is wrong with each
 * operation: a declaration missing, twice or outside its catalogue, a controller not named for its
 * operation, a path parameter that nothing resolves, an operation declared twice, and the rules of the
 * declarations made where they apply, first-party only and keeping its own transactions
 * ({@see OperationDeclarations}). A file named `frontend*.php` is loaded under the first-party
 * declaration, as {@see OperationDeclarations::routeFileMiddleware()} says.
 */
final readonly class RouteWalk
{
    /**
     * @param  Application  $app  The test's application.
     */
    public function __construct(private Application $app) {}

    /**
     * Load every route file of a folder as the application does, each under the middleware its name
     * gives it, keeping every route added.
     *
     * @param  string  $folder  The folder, such as `routes/api`.
     * @return list<Route>
     */
    public function load(string $folder): array
    {
        $collection = new RecordingRouteCollection;
        $router = new Router($this->app->make('events'), $this->app);
        $router->setRoutes($collection);
        $applicationRouter = $this->app->make('router');
        RouteFacade::swap($router);
        try {
            $files = glob($folder.'/*.php') ?: [];
            sort($files);
            foreach ($files as $file) {
                $router->prefix('api/v1')->middleware(OperationDeclarations::routeFileMiddleware($file))->group($file);
            }
        } finally {
            RouteFacade::swap($applicationRouter);
        }

        return $collection->added;
    }

    /**
     * Everything wrong with a set of operations' routes.
     *
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    public function findings(array $routes): array
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $resolvers = $this->app->make(PathRecords::class);
        $findings = [];
        $places = [];
        $controllers = [];
        foreach ($routes as $route) {
            $where = implode('|', $route->methods()).' '.$route->uri();
            if (! $operations->isOperation($route)) {
                $findings[] = "{$where}: is not in the api group";

                continue;
            }
            foreach ($operations->problems($route) as $problem) {
                $findings[] = "{$where}: {$problem}";
            }
            foreach ($route->parameterNames() as $parameter) {
                if (! $resolvers->has($parameter)) {
                    $findings[] = "{$where}: nothing resolves the path parameter {$parameter}";
                }
            }
            $place = $route->methods()[0].' '.$route->uri();
            if (isset($places[$place])) {
                $findings[] = "{$where}: is declared twice";
            }
            $places[$place] = true;
            $controller = (string) $route->getControllerClass();
            if (isset($controllers[$controller])) {
                $findings[] = "{$where}: {$controller} is the controller of two routes";
            }
            $controllers[$controller] = true;
        }

        return $findings;
    }
}
