<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Verb;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\PermissionRoute;
use App\Services\Contract\PermissionCatalogue;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\Page;
use App\Support\Permissions\PermissionDetails;
use App\Support\Permissions\RoutePermission;
use Illuminate\Routing\Route;
use Tests\Support\Standards\PartType;
use Tests\Support\Standards\PathCensus;
use Tests\Support\Standards\PathRoute;
use Tests\Support\Standards\PathRule;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test's checks of how operations declare their permissions (docs/design.md API-10, PRM-15;
 * docs/codingStandards.md, API), each failing a route by name with its reason:
 *
 * - a path that breaks the path rule ({@see PathRule});
 * - a resource named by `byPath(resource:)` where the path's own word already reads as that name, and an action
 *   named by `byPath(action:)` where the method or the path's verb already reads as it;
 * - an action that is not the method's or the path's verb, outside the forms that name no key;
 * - a custom method whose permission's action is not its path's verb, but for one that asks All permissions,
 *   names its action (`byPath(action:)`), or is a preview whose path ends in `preview`;
 * - a preview built in for a holder that the operation it previews is not;
 * - an action named whose key no operation of its resource asks without naming it;
 * - a route declared a part of its record that is not in the census of such routes ({@see PathCensus::PART_OF}),
 *   a line of that census whose route no longer declares it, one whose path ends in a verb, and one that declares
 *   a credential change;
 * - a verb of the catalogue whose name breaks the rule of a verb's name;
 * - two operations of one key that say otherwise of who holds it: a role, good standing, any signed-in person
 *   or a relationship ({@see PermissionCatalogue::holderDisagreements()});
 * - a built-in permission that names nobody;
 * - a PUT whose permission's action is create: an operation that makes a record a client reads under that name
 *   is a POST to its collection, and a PUT asks edit;
 * - a relationship to a path parameter the path does not have, which the declarations' own problems name
 *   ({@see OperationDeclarations}) and the route walk reports;
 * - a controller whose code names a permission its route declares neither by its path nor by `AlsoAsks`;
 * - a resource with no group, or named at its collection or record under several tags but a built-in one the facts place under one of them
 *   ({@see PermissionCatalogue::resourceGroups()});
 * - a tag whose operations ask permissions of two areas, All permissions aside.
 *
 * Today's routes name their keys and break the path rule by design, until every route declares its permission
 * by rule. So over them the walk holds the checks of the forms, which only a route of a form meets, and the verbs'
 * names. Six checks hold every route only once {@see self::EVERY_ROUTE_DECLARES_BY_RULE} is true: the path rule,
 * the action and the custom method's verb over keys named on routes, the controllers' names, the groups and one
 * area for a tag. On constructed routes the tests hold all of them.
 */
final readonly class PermissionRuleWalk
{
    /**
     * The switch: whether every route of the API declares its permission by rule, so that every check holds every
     * route. The package that moves the routes onto the forms sets it true.
     */
    public const bool EVERY_ROUTE_DECLARES_BY_RULE = true;

    /** How a key is found written as text in a controller's code. */
    private const string KEY_IN_TEXT = "/'((?:members|money|events|certifications|access|messages|reports|system)\\.[a-z][A-Za-z0-9]*(?:\\.[a-z][A-Za-z0-9]*){0,2})'/";

    /**
     * @param  OperationDeclarations  $operations  Reads each route's declarations.
     * @param  PathRule  $pathRule  The path rule, with its censuses.
     * @param  array<string, PartType>  $partOf  The census of routes declared a part of their record.
     * @param  PermissionDetails  $details  The facts, whose groups place a resource no route names.
     */
    public function __construct(
        private OperationDeclarations $operations,
        private PathRule $pathRule = new PathRule,
        private array $partOf = PathCensus::PART_OF,
        private PermissionDetails $details = new PermissionDetails,
    ) {}

    /**
     * Every finding over a set of operations' routes.
     *
     * @param  list<Route>  $routes  The routes.
     * @param  bool  $everyRoute  Whether every check holds every route, or only a route of a form those of the forms.
     * @return list<string>
     */
    public function findings(array $routes, bool $everyRoute): array
    {
        $declared = [];
        foreach ($routes as $route) {
            if (! $this->operations->isOperation($route)) {
                continue;
            }
            try {
                $declared[] = [$route, $this->operations->read($route), $this->formOf($route)];
            } catch (\LogicException) {
                // A route that does not declare itself whole is the walk's finding already.
            }
        }
        $findings = [];
        foreach ($declared as [, $operation, $form]) {
            $where = "{$operation->method} {$operation->path}";
            foreach ($this->routeFindings($operation, $form, $everyRoute) as $finding) {
                $findings[] = "{$where}: {$finding}";
            }
        }
        $findings = [...$findings, ...$this->previewFindings($declared), ...$this->namedActionFindings($declared), ...$this->partOfFindings($declared, $everyRoute), ...$this->holderFindings($declared)];
        foreach (StandardsChecker::verbFindings(array_map(static fn (Verb $verb): string => $verb->value, Verb::cases())) as $finding) {
            $findings[] = "the verb {$finding->function}: {$finding->detail}";
        }
        if ($everyRoute) {
            $findings = [...$findings, ...$this->pathFindings($declared), ...$this->groupFindings($declared), ...$this->areaFindings($declared)];
        }

        return $findings;
    }

    /**
     * What is wrong with one route's own declaration.
     *
     * @param  OperationDeclaration  $operation  What it declares.
     * @param  ?PermissionRoute  $form  Its form; null for a route that names its key or is public.
     * @param  bool  $everyRoute  Whether a route that names its key is held too.
     * @return list<string>
     */
    private function routeFindings(OperationDeclaration $operation, ?PermissionRoute $form, bool $everyRoute): array
    {
        $key = $operation->permissionKey;
        if ($form === null && ! $everyRoute) {
            return [];
        }
        // A public operation's controller is read too: a permission its code asks must be declared beside it.
        $findings = $everyRoute ? $this->undeclaredInCode($operation) : [];
        if ($key === null) {
            return $findings;
        }
        $verb = RoutePermission::verbOf($operation->method, $operation->path);
        $action = in_array($key, PermissionCatalogue::NOT_RESOURCE_AND_ACTION, true) ? null : substr($key, (int) strrpos($key, '.') + 1);
        if ($form !== null && $form->has(PermissionRoute::RESOURCE) && $form->part(PermissionRoute::RESOURCE)[0] === RoutePermission::ruleResource($operation->method, $operation->path)) {
            $findings[] = "names its resource {$form->part(PermissionRoute::RESOURCE)[0]}, which its path's own word already reads as";
        }
        $methodAction = self::methodAction($operation);
        if ($form !== null && $form->part(PermissionRoute::ACTION) === [$methodAction]) {
            $findings[] = "names its action {$methodAction}, which its ".($verb !== null ? "path's verb" : 'method').' already reads as';
        }
        if ($form === null && $action !== $methodAction) {
            $findings[] = "asks {$key}, whose action is not ".($verb !== null ? "its path's verb {$verb->value}" : "its method's, {$methodAction}").', and it declares no form that allows another';
        }
        if ($operation->method === 'PUT' && $action === 'create') {
            $findings[] = "is a PUT that asks {$key}: an operation that makes a record is a POST to its collection, and a PUT asks edit";
        }
        $sharing = $form !== null && ($form->has(PermissionRoute::ACTION) || $form->form === PermissionRoute::ALL_PERMISSIONS
            || ($form->form === PermissionRoute::PREVIEW && $verb === Verb::Preview));
        if ($verb !== null && $action !== $verb->value && ! $sharing) {
            $findings[] = "is a custom method whose permission {$key} does not ask its path's verb {$verb->value}";
        }
        $builtIn = $form !== null && ($form->has(PermissionRoute::ALSO_FOR) || $form->has(PermissionRoute::ONLY_FOR) || $form->has(PermissionRoute::ALSO_FOR_EACH) || $form->has(PermissionRoute::ONLY_FOR_EACH));
        if ($builtIn && $operation->builtInHolders() === []) {
            $findings[] = "builds {$key} in for nobody";
        }

        return $findings;
    }

    /**
     * Each permission a controller's code names that its route declares neither by its path nor by `AlsoAsks`.
     *
     * @param  OperationDeclaration  $operation  What it declares.
     * @return list<string>
     */
    private function undeclaredInCode(OperationDeclaration $operation): array
    {
        $findings = [];
        foreach ($this->namedInCode($operation->controller) as $named) {
            if ($named !== $operation->permissionKey && ! in_array($named, $operation->alsoAsks, true)) {
                $findings[] = "its controller names the permission {$named}, which its route declares neither by its path nor by AlsoAsks";
            }
        }

        return $findings;
    }

    /**
     * Each preview built in for a holder that the operation it previews is not built in for. A preview's holders
     * are at most its operation's; good standing, given to the one key both ask, is held the same by the check of
     * one key's holders.
     *
     * @param  list<array{0: Route, 1: OperationDeclaration, 2: ?PermissionRoute}>  $declared  The routes.
     * @return list<string>
     */
    private function previewFindings(array $declared): array
    {
        $byId = [];
        foreach ($declared as [, $operation]) {
            $byId[$operation->operationId] = $operation;
        }
        $findings = [];
        foreach ($declared as [, $operation, $form]) {
            $previewed = $form?->form === PermissionRoute::PREVIEW ? ($byId[$form->part(PermissionRoute::OPERATION)[0]] ?? null) : null;
            if ($previewed === null) {
                continue;
            }
            $where = "{$operation->method} {$operation->path}";
            foreach ($operation->builtInHolders() as $holder) {
                if (! in_array($holder, $previewed->builtInHolders(), true)) {
                    $findings[] = "{$where}: is built in for ".(is_string($holder) ? $holder : 'a relationship to each record').", which {$previewed->operationId} it previews is not";
                }
            }
        }

        return $findings;
    }

    /**
     * Each route that names its action and asks a key no operation asks without naming it: by its method, its
     * path's verb or as a part of its record. A named action shares the permission of another operation of its
     * resource, and makes none.
     *
     * @param  list<array{0: Route, 1: OperationDeclaration, 2: ?PermissionRoute}>  $declared  The routes.
     * @return list<string>
     */
    private function namedActionFindings(array $declared): array
    {
        $everyRecordKey = static fn (string $key): string => str_replace('.'.RoutePermission::MINE.'.', '.', $key);
        $naming = [];
        $asked = [];
        foreach ($declared as [, $operation, $form]) {
            if ($operation->permissionKey === null || ! in_array($form?->form, [PermissionRoute::BY_PATH, PermissionRoute::PART_OF], true)) {
                continue;
            }
            if ($form->has(PermissionRoute::ACTION) && $form->part(PermissionRoute::ACTION) !== [self::methodAction($operation)]) {
                $naming[] = $operation;
            } else {
                $asked[$everyRecordKey($operation->permissionKey)] = true;
            }
        }
        $findings = [];
        foreach ($naming as $operation) {
            $key = $everyRecordKey((string) $operation->permissionKey);
            if (! isset($asked[$key])) {
                $findings[] = "{$operation->method} {$operation->path}: names its action, and asks {$key}, which no operation of its resource asks without naming it";
            }
        }

        return $findings;
    }

    /**
     * The census of routes declared a part of their record: each so declared is a line, each line's route is so
     * declared, where the routes are every operation's, and none ends in a verb or declares a credential change.
     *
     * @param  list<array{0: Route, 1: OperationDeclaration, 2: ?PermissionRoute}>  $declared  The routes.
     * @param  bool  $everyRoute  Whether the routes are every operation's, so every line's route is among them.
     * @return list<string>
     */
    private function partOfFindings(array $declared, bool $everyRoute): array
    {
        $findings = [];
        $declaring = [];
        foreach ($declared as [, $operation, $form]) {
            if ($form?->form !== PermissionRoute::PART_OF) {
                continue;
            }
            $where = "{$operation->method} {$operation->path}";
            $declaring[$operation->operationId] = true;
            if (! isset($this->partOf[$operation->operationId])) {
                $findings[] = "{$where}: declares itself a part of its record, and {$operation->operationId} is no line of the census of parts declared so";
            }
            if (RoutePermission::verbOf($operation->method, $operation->path) !== null) {
                $findings[] = "{$where}: declares itself a part of its record, and its path ends in a verb";
            }
            if ($operation->credentialChange !== null) {
                $findings[] = "{$where}: declares itself a part of its record, and declares a credential change";
            }
        }
        foreach ($everyRoute ? array_keys($this->partOf) : [] as $operationId) {
            if (! isset($declaring[$operationId])) {
                $findings[] = "the census of parts declared so names {$operationId}, which no longer declares itself a part of its record";
            }
        }

        return $findings;
    }

    /**
     * Two operations of one key that say otherwise of who holds it.
     *
     * @param  list<array{0: Route, 1: OperationDeclaration, 2: ?PermissionRoute}>  $declared  The routes.
     * @return list<string>
     */
    private function holderFindings(array $declared): array
    {
        return array_map(static fn (array $found): string => "{$found[0]->method} {$found[0]->path}: {$found[1]}",
            PermissionCatalogue::holderDisagreements(array_map(static fn (array $entry): OperationDeclaration => $entry[1], $declared)));
    }

    /**
     * The path rule over the routes.
     *
     * @param  list<array{0: Route, 1: OperationDeclaration, 2: ?PermissionRoute}>  $declared  The routes.
     * @return list<string>
     */
    private function pathFindings(array $declared): array
    {
        $routes = array_map(static fn (array $entry): PathRoute => new PathRoute($entry[1]->method, '/'.implode('/', RoutePermission::segments($entry[1]->path)), $entry[1]->operationId,
            $entry[1]->firstParty, $entry[1]->method === 'GET' && self::respondsWithPage($entry[1]->controller)), $declared);

        return array_map(static fn (string $line): string => "the path rule: {$line}", $this->pathRule->lines($routes));
    }

    /**
     * Each resource a key is of that has no group, or that routes of two tags name at its collection or record,
     * and each group the facts give that they need not or cannot.
     *
     * @param  list<array{0: Route, 1: OperationDeclaration, 2: ?PermissionRoute}>  $declared  The routes.
     * @return list<string>
     */
    private function groupFindings(array $declared): array
    {
        $findings = [];
        PermissionCatalogue::resourceGroups(array_map(static fn (array $entry): OperationDeclaration => $entry[1], $declared), $this->details->groups, $findings);

        return $findings;
    }

    /**
     * Each tag whose operations ask permissions of two areas, All permissions aside.
     *
     * @param  list<array{0: Route, 1: OperationDeclaration, 2: ?PermissionRoute}>  $declared  The routes.
     * @return list<string>
     */
    private function areaFindings(array $declared): array
    {
        $areas = [];
        foreach ($declared as [, $operation]) {
            if ($operation->permissionKey !== null && $operation->permissionKey !== RoutePermission::ALL_PERMISSIONS) {
                $areas[RoutePermission::tagOf($operation->controller)][explode('.', $operation->permissionKey)[0]] = true;
            }
        }
        $findings = [];
        foreach ($areas as $tag => $of) {
            if (count($of) > 1) {
                $findings[] = "the tag {$tag}: its operations ask permissions of the areas ".implode(', ', array_keys($of));
            }
        }

        return $findings;
    }

    /**
     * The keys a controller's code names: a case of the catalogue, or a key written as text.
     *
     * @param  string  $controller  The controller's class.
     * @return list<string>
     */
    private function namedInCode(string $controller): array
    {
        if (! class_exists($controller)) {
            return [];
        }
        $code = (string) file_get_contents((string) (new \ReflectionClass($controller))->getFileName());
        $named = [];
        preg_match_all('/\bPermission::([A-Z][A-Za-z0-9]*)\b/', $code, $cases);
        foreach ($cases[1] as $case) {
            $permission = defined(Permission::class.'::'.$case) ? constant(Permission::class.'::'.$case) : null;
            if ($permission instanceof Permission) {
                $named[] = $permission->value;
            }
        }
        preg_match_all(self::KEY_IN_TEXT, $code, $texts);
        foreach ($texts[1] as $text) {
            if (Area::tryFrom(explode('.', $text)[0]) !== null && substr_count($text, '.') >= 1) {
                $named[] = $text;
            }
        }

        return array_values(array_unique($named));
    }

    /**
     * The form a route declares its permission by; null for one that names its key or is public.
     *
     * @param  Route  $route  The route.
     */
    private function formOf(Route $route): ?PermissionRoute
    {
        foreach ($route->middleware() as $middleware) {
            $middleware = (string) $middleware;
            if (str_starts_with($middleware, CheckPermission::class.':')) {
                $values = explode(',', substr($middleware, strlen(CheckPermission::class) + 1));

                return in_array($values[0], PermissionRoute::FORMS, true) ? PermissionRoute::parse($values) : null;
            }
        }

        return null;
    }

    /**
     * The action an operation's path's verb reads as, or else its method's.
     *
     * @param  OperationDeclaration  $operation  The operation.
     */
    private static function methodAction(OperationDeclaration $operation): string
    {
        return RoutePermission::verbOf($operation->method, $operation->path)->value
            ?? (['GET' => 'view', 'HEAD' => 'view', 'POST' => 'create', 'PUT' => 'edit', 'PATCH' => 'edit', 'DELETE' => 'delete'][$operation->method] ?? '');
    }

    /**
     * Whether a controller's `__invoke` answers a page of `items`.
     *
     * @param  string  $controller  The controller's class.
     */
    private static function respondsWithPage(string $controller): bool
    {
        if (! method_exists($controller, '__invoke')) {
            return false;
        }
        $returned = (new \ReflectionMethod($controller, '__invoke'))->getReturnType();
        foreach ($returned instanceof \ReflectionUnionType ? $returned->getTypes() : [$returned] as $type) {
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            if ($name !== null && ($name === Page::class || (class_exists($name) && property_exists($name, 'items')))) {
                return true;
            }
        }

        return false;
    }
}
