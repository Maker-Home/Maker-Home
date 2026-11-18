<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\TakesInclude;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\People\Person;
use App\Services\Contract\ListFilterSchemas;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\Page;
use App\Support\Api\PathRecords;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\Filter;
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
 * declaration, as {@see OperationDeclarations::routeFileMiddleware()} says. Only a GET of one record takes
 * `include`, and a list include is continued by a list under its read's path with the include's own
 * permission, reauthentication and scopes.
 *
 * It also holds a census of the operations about a person (R129, SEC-10, R255): an operation whose
 * controller is given a person, or a record of one person, for a parameter of its path names that person,
 * so a caller who may not see them is answered as for an id that names nobody. It passes only where the
 * operation says so ({@see CheckPermission::namingPerson()}, or an answer that is that person's record),
 * where its permission is one no role and no key gives for another's record, only the relationship own,
 * or where it is in {@see self::notNamingPerson()} with its reason. Any other fails by name, so a
 * declaration of false is never passed because a row was written to match it.
 *
 * And it holds a census of the filters of lists (API-5, SEC-10): every filter of a list and of a
 * neighbors read says which field of a row it reads, or the permission that shows what it reads, or is
 * in {@see self::filtersEveryoneSees()} with its reason.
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
            if (! $this->namesItsPerson($operations, $route)) {
                $findings[] = "{$where}: is given the person its path names and does not name them: it declares neither namingPerson nor an answer that is their record, and its permission is not one only the relationship own gives";
            }
        }

        return [...$findings, ...$this->includeFindings($operations, $routes), ...$this->filterFindings($routes)];
    }

    /**
     * The census of what a list's filters read (docs/design.md API-5, SEC-10): every filter of a list,
     * and of a neighbors read, says which field of a row it reads, or the permission that shows what it
     * reads ({@see Filter}), or is in {@see self::filtersEveryoneSees()} with its reason. An order needs
     * neither: each value of `sort` names the field it orders by, which the generator holds to a field
     * of a row.
     *
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function filterFindings(array $routes): array
    {
        $findings = [];
        $everyoneSees = self::filtersEveryoneSees();
        foreach ($this->listFilters($routes) as $operationId => $list) {
            foreach (array_diff($list['filters'], $list['declared']) as $field) {
                if (! isset($everyoneSees["{$operationId} {$field}"])) {
                    $findings[] = "{$operationId}: its filter {$field} says neither which field of a row it reads nor the permission that shows what it reads, and is not on the list of filters every caller of the list sees";
                }
            }
        }

        return $findings;
    }

    /**
     * Every list and neighbors read among some routes, by its operation's id: the filters its request
     * takes, the page's fields and `sort` aside, those of them it declares with {@see Filter}, and
     * whether it takes `sort`. A list answers `items`, a page of them or every one; a neighbors read
     * answers {@see ListNeighbors}.
     *
     * @param  list<Route>  $routes  The routes.
     * @return array<string, array{filters: list<string>, declared: list<string>, sorted: bool}>
     */
    public function listFilters(array $routes): array
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $lists = [];
        foreach ($routes as $route) {
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            if ($declared->method !== 'GET' || ! class_exists($declared->controller) || ! method_exists($declared->controller, '__invoke')) {
                continue;
            }
            $invoke = new \ReflectionMethod($declared->controller, '__invoke');
            $request = null;
            foreach ($invoke->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof \ReflectionNamedType && is_a($type->getName(), ApiRequest::class, true)) {
                    $request = $type->getName();
                }
            }
            if ($request === null || ! self::answersList($invoke)) {
                continue;
            }
            $reflection = new \ReflectionClass($request);
            $rules = $reflection->newInstanceWithoutConstructor()->rules();
            $fields = array_values(array_filter(array_map('strval', array_keys($rules)),
                static fn (string $field): bool => ! str_contains($field, '.') && ! in_array($field, [...ContractFrame::PAGE_PARAMETERS, ListFilterSchemas::SORT], true)));
            $lists[$declared->operationId] = [
                'filters' => $fields,
                'declared' => array_map(static fn (\ReflectionAttribute $filter): string => $filter->newInstance()->field, $reflection->getAttributes(Filter::class)),
                'sorted' => array_key_exists(ListFilterSchemas::SORT, $rules),
            ];
        }
        ksort($lists, SORT_STRING);

        return $lists;
    }

    /**
     * Whether an operation answers a list or a record's neighbors in one: a {@see Page}, a class with
     * `items`, or {@see ListNeighbors}.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     */
    private static function answersList(\ReflectionMethod $invoke): bool
    {
        $returned = $invoke->getReturnType();
        $types = $returned instanceof \ReflectionUnionType ? $returned->getTypes() : [$returned];
        foreach ($types as $type) {
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            if ($name !== null && ($name === Page::class || $name === ListNeighbors::class || (class_exists($name) && property_exists($name, 'items')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * What is wrong with the includes of the reads among some routes (R577, R578): only a GET of one
     * record takes `include`, and a list include is continued by a list under its read's path that asks
     * the same permission, reauthentication and scopes as the include.
     *
     * @param  OperationDeclarations  $operations  The reader of declarations.
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function includeFindings(OperationDeclarations $operations, array $routes): array
    {
        $includes = $this->app->make(RecordIncludes::class);
        $byId = [];
        foreach ($routes as $route) {
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            $byId[$declared->operationId] = $declared;
        }
        $findings = [];
        foreach ($byId as $id => $declared) {
            $reads = in_array($id, $includes->reads(), true);
            if (! $reads && ! self::requestTakesInclude($declared->controller)) {
                continue;
            }
            if ($declared->method !== 'GET' || preg_match('/\{[^}]+\}$/', $declared->path) !== 1) {
                $findings[] = "{$id}: takes include, and only a GET of one record does";
            }
            foreach ($reads ? $includes->of($id) : [] as $include) {
                $name = (string) $include->name()->value;
                $continuedBy = $include->continuedBy();
                if ($continuedBy === null) {
                    continue;
                }
                $list = $byId[$continuedBy] ?? null;
                if ($list === null || $list->method !== 'GET' || ! str_starts_with($continuedBy, 'list') || ! str_starts_with($list->path, $declared->path.'/')) {
                    $findings[] = "{$id}: its include {$name} is continued by {$continuedBy}, which is not a list under its path";

                    continue;
                }
                $scopes = array_map(static fn (TokenScope $scope): string => $scope->value, $include->scopes());
                $listScopes = array_map(static fn (TokenScope $scope): string => $scope->value, $list->scopes);
                sort($scopes);
                sort($listScopes);
                if ($list->permission !== $include->permission() || $list->reauthentication !== $include->reauthentication() || $scopes !== $listScopes) {
                    $findings[] = "{$id}: its include {$name} asks another permission, reauthentication or scopes than {$continuedBy}, which continues it";
                }
            }
        }

        return $findings;
    }

    /**
     * Whether an operation's form request takes `include`.
     *
     * @param  string  $controller  The operation's controller.
     */
    private static function requestTakesInclude(string $controller): bool
    {
        if (! class_exists($controller) || ! method_exists($controller, '__invoke')) {
            return false;
        }
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && class_exists($type->getName()) && in_array(TakesInclude::class, class_uses($type->getName()) ?: [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an operation passes the census: it is given no person, or no record of one person, by its
     * path; or it names that person; or its permission reaches another's record by nothing but the
     * relationship own; or it is on the list with its reason. One that does not declare itself whole, or
     * has no single-action controller, is reported for that and passes here.
     *
     * @param  OperationDeclarations  $operations  The reader of declarations.
     * @param  Route  $route  An operation's route.
     */
    private function namesItsPerson(OperationDeclarations $operations, Route $route): bool
    {
        try {
            $declared = $operations->read($route);
        } catch (\LogicException) {
            return true;
        }
        if (! class_exists($declared->controller) || ! method_exists($declared->controller, '__invoke')) {
            return true;
        }
        if ($declared->namesPathPerson || array_key_exists($declared->operationId, self::notNamingPerson())) {
            return true;
        }
        $permission = $declared->permission;
        if ($permission !== null && self::ownAlone($permission)) {
            return true;
        }
        foreach ((new \ReflectionMethod($declared->controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (in_array($parameter->getName(), $route->parameterNames(), true) && $type instanceof \ReflectionNamedType
                && (is_a($type->getName(), Person::class, true) || is_a($type->getName(), RecordOfPerson::class, true))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a permission is held for a record by the relationship own alone: no level of a role
     * includes it, no key may hold it, and no relationship but own gives it.
     *
     * @param  Permission  $permission  The permission.
     */
    private static function ownAlone(Permission $permission): bool
    {
        return $permission->level() === Level::None && $permission->personOnly() && $permission->relationships() === [Relationship::Own];
    }

    /**
     * The filters of lists that read no field of a row and that every caller of the list may use, by the
     * list's operation id and the filter, each with its reason. A filter added here is a review point.
     *
     * @return array<string, string> `<operationId> <filter>` to its reason.
     */
    public static function filtersEveryoneSees(): array
    {
        return [
            'listPlugins state' => 'A plugin\'s state is no field of a row of the list but a part of its settings, which the permission to view plugins shows; a list asked for one state keeps only the plugins whose settings the caller may see before it is paged, so it tells nothing of the others.',
            'listSearchGroups resultLimit' => 'It says how many lines each group answers, as a page\'s limit does, and filters on no field.',
            'listSavedViews mine' => 'It asks for the caller\'s own views alone, by who the caller is, and reads no field of a view.',
        ];
    }

    /**
     * The operations given the person their path names that do not name that person, each with its
     * reason, and each with a test that a person it must not give is answered as an id that names nobody.
     * An operation added here is a review point.
     *
     * @return array<string, string> The operation's id to its reason.
     */
    public static function notNamingPerson(): array
    {
        return [
            'readDirectoryEntry' => 'The directory shows a listed member to every member in good standing, who may see no one\'s name by a role, so the directory itself decides whom it gives (DIR-1 to DIR-4).',
            'readDirectoryPhoto' => 'The directory shows a listed member\'s photo to every member in good standing, who may see no one\'s name by a role, so the directory itself decides whose photo it gives (DIR-1 to DIR-4).',
            'changeSavedView' => 'A saved view is reached only by the person who saved it, by the relationship own, so the step for records answers anyone else\'s view as not found and its maker always sees their own name.',
            'readEventWaitlistEntry' => 'A place on a waitlist may be an address\'s alone, with no person to name: it is reached by its person through own, by its own link, or by a role that manages events, and the person it holds is given only where the caller may see their name (EVT-31).',
            'leaveEventWaitlist' => 'A place on a waitlist may be an address\'s alone, with no person to name: it is reached by its person through own, by its own link, or by a role that manages events, and the person it holds is given only where the caller may see their name (EVT-31).',
            'acceptWaitlistOffer' => 'A place on a waitlist may be an address\'s alone, with no person to name: it is reached by its person through own, by its own link, or by a role that manages events, and the person it holds is given only where the caller may see their name (EVT-31).',
            'readPersonCalendarFeed' => 'A calendar program cannot sign in, so a person\'s private feed is public and its credential is the secret in its address: a person whose secret the call does not hold is answered as an id that names nobody, and the feed gives no field of the person (EVT-14, API-23).',
            'markRegistrationNoShow' => 'A class\'s roster names each person registered to whoever takes its attendance, an instructor of the class among them, who may see no one\'s name by a role, so the roster itself decides whom it gives; the registration is reached as a record of its class (EVT-9, EVT-11).',
            'clearRegistrationNoShow' => 'A class\'s roster names each person registered to whoever takes its attendance, an instructor of the class among them, who may see no one\'s name by a role, so the roster itself decides whom it gives; the registration is reached as a record of its class (EVT-9, EVT-11).',
            'clearRegistrationCompletion' => 'A class\'s roster names each person registered to whoever takes its attendance, an instructor of the class among them, who may see no one\'s name by a role, so the roster itself decides whom it gives; the registration is reached as a record of its class (EVT-9, EVT-11).',
            'removeSavedView' => 'A saved view is reached only by the person who saved it, by the relationship own, so the step for records answers anyone else\'s view as not found and its maker always sees their own name.',
            'readEventRegistrationPhoto' => 'A class\'s roster shows each person confirmed with their photo to the class\'s instructor, who may see no one\'s name by a role, so the registration\'s reach decides whose photo it gives: an admin who reads the roster or an instructor of that class, for a registration confirmed (POR-12, MEM-13).',
            'readEventInstructorPhoto' => 'A class\'s page shows the photo each instructor gave to everyone who may read the class whole, signed in or not, so the event decides whose photo it gives: a person who teaches it (EVT-11, MEM-13).',
        ];
    }
}
