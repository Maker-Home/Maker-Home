<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Enums\Catalogue\TokenScope;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Walks the API's route files as the application loads them, and says what is wrong with each
 * operation: a declaration missing, twice or outside its catalogue, a controller not named for its
 * operation, a path parameter that nothing resolves, an operation declared twice, and one that differs
 * from the designed contract in its path, method, id, tag or four declarations.
 */
final readonly class RouteWalk
{
    /**
     * @param  Application  $app  The test's application.
     * @param  array<string, mixed>  $contract  The designed contract.
     */
    public function __construct(
        private Application $app,
        private array $contract,
    ) {}

    /**
     * Load every route file of a folder as the application does, keeping every route added.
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
                $router->prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group($file);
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
            $findings = [...$findings, ...$this->againstContract($route, $where)];
        }

        return $findings;
    }

    /**
     * Where an operation differs from the designed contract.
     *
     * @param  Route  $route  The operation's route.
     * @param  string  $where  How a finding names it.
     * @return list<string>
     */
    private function againstContract(Route $route, string $where): array
    {
        $operations = $this->app->make(OperationDeclarations::class);
        try {
            $declared = $operations->read($route);
        } catch (\LogicException) {
            return [];
        }
        $designed = $this->contract['paths']['/'.$route->uri()][strtolower($declared->method)] ?? null;
        if (! is_array($designed)) {
            return ["{$where}: is not an operation of the designed contract"];
        }
        $findings = [];
        $tag = ucfirst((string) ($designed['tags'][0] ?? ''));
        $expected = OperationDeclarations::CONTROLLER_NAMESPACE.$tag.'\\'.ucfirst((string) $designed['operationId']);
        if ($declared->controller !== $expected) {
            $findings[] = "{$where}: the contract's operation is {$expected}";
        }
        $facts = [
            'x-permission' => [$designed['x-permission'] ?? null, $declared->permission->value ?? 'public'],
            'x-rateLimitClass' => [$designed['x-rateLimitClass'] ?? null, $declared->rateLimitClass->value],
            'x-freshProof' => [$designed['x-freshProof'] ?? null, $declared->freshProof->value],
            'x-scopes' => [$designed['x-scopes'] ?? null, array_map(static fn (TokenScope $scope): string => $scope->value, $declared->scopes)],
        ];
        foreach ($facts as $name => [$contract, $code]) {
            if ($contract !== $code) {
                $findings[] = "{$where}: declares {$name} ".json_encode($code).' where the contract has '.json_encode($contract);
            }
        }

        return $findings;
    }
}
