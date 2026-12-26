<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\Includes\KeptByFilter;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\Verb;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\NoKeyYet;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Purchases\PurchaseSecretRequest;
use App\Http\Requests\TakesInclude;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\People\Person;
use App\Services\Contract\DeclaredTypes;
use App\Services\Contract\ListFilterSchemas;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\Page;
use App\Support\Api\PathRecords;
use App\Support\Api\TokenChoice;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\Filter;
use App\Support\Contract\SecretInput;
use App\Support\Permissions\GrantedPermissions;
use App\Support\Permissions\RoutePermission;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Walks the API's route files as the application loads them and says what is wrong with each operation: a declaration
 * missing, twice or outside its catalogue, a controller not named for its operation, a path parameter that nothing
 * resolves, an operation declared twice, the rules of the declarations where they apply, and the four censuses it holds
 * (SEC-10, API-5, API-26, API-10).
 *
 * The censuses hold what a declaration alone cannot: an operation whose controller is given a person for a parameter of
 * its path names that person, so a caller who may not read them is answered as for an id that names nobody, and passes
 * only where the operation says so, where its permission reaches no other's record, or by a row with its reason, so a
 * declaration of false is never passed because a row was written to match it; every write declares the record whose
 * version tag it takes, or none with its reason; every filter of a list says which field of a row it reads or the
 * permission that shows it, or is named with its reason; and every operation declares its permission as the permission
 * walk holds it. An operation whose id begins `list` answers a page of a list, and one that answers a page begins
 * `list` (API-5).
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
     * Everything wrong with a set of operations' routes. The checks that hold only the whole set (the path rule
     * with its censuses, each resource's group, each tag's area) run where the routes are every operation's.
     *
     * @param  list<Route>  $routes  The routes.
     * @param  bool  $everyRoute  Whether the routes are every operation the server serves.
     * @return list<string>
     */
    public function findings(array $routes, bool $everyRoute = false): array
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
                $findings[] = "{$where}: is given the person its path names and does not name them: it declares neither addressesPerson nor an answer that is their record, and its permission is not one only the relationship own gives";
            }
        }

        return [...$findings, ...$this->includeFindings($operations, $routes), ...$this->filterFindings($routes), ...$this->pageFindings($operations, $routes), ...$this->credentialFindings($operations, $routes), ...$this->idempotencyFindings($operations, $routes), ...$this->noTagFindings($operations, $routes), ...$this->idFindings($operations, $routes), ...$this->statusFindings($operations, $routes), ...self::choiceFindings($operations, $routes, false),
            ...(new PermissionRuleWalk($operations))->findings($routes, $everyRoute)];
    }

    /**
     * What is wrong with how operations fall into the entries of a personal token's choice
     * (API-18, API-24): every operation open to a personal token (it takes everything, and is neither
     * first-party nor closed) asks a permission and is decided by a narrowed token's choice and falls into exactly one entry,
     * the one of its permission's area for reading where it is a GET and for changing otherwise; every entry of
     * the catalogue is for one area and one of reading and changing, or is the admin work, which alone carries
     * the person's roles; and, asked of every route, every entry has an operation that falls into it, the
     * admin work one that asks it beside its area's entry. Nothing is kept by hand: an operation added later
     * falls in by its declaration.
     *
     * @param  OperationDeclarations  $operations  Reads each operation.
     * @param  list<Route>  $routes  The routes.
     * @param  bool  $everyRoute  Whether the routes are every operation's, so every entry must include one.
     * @param  ?\Closure(OperationDeclaration): list<TokenScope>  $entriesOf  The entries an operation falls into;
     *                                                                        {@see TokenChoice} by default.
     * @return list<string>
     */
    public static function choiceFindings(OperationDeclarations $operations, array $routes, bool $everyRoute, ?\Closure $entriesOf = null): array
    {
        $entriesOf ??= static fn (OperationDeclaration $declared): array => TokenChoice::decides($declared) && $declared->permission !== null
            ? [TokenChoice::entryFor($declared->permission, $declared->method !== 'GET')]
            : [];
        $findings = [];
        $entries = array_values(array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope->isChoice()));
        foreach ($entries as $entry) {
            $area = $entry->area();
            if ($area === null ? ($entry !== TokenScope::RolePowers || ! $entry->carriesRoles() || $entry->changes()) : ($entry->carriesRoles() || TokenScope::entry($area, $entry->changes()) !== $entry)) {
                $findings[] = "the entry {$entry->value} is neither one area's reading or changing nor the admin work";
            }
        }
        $reached = [];
        foreach ($routes as $route) {
            if (! $operations->isOperation($route)) {
                continue;
            }
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            $permission = $declared->permission;
            if ($declared->firstParty || $declared->credentialChange !== null || ! in_array(TokenScope::Everything, $declared->scopes, true)) {
                continue;
            }
            if ($permission === null) {
                $findings[] = "{$declared->operationId}: takes the scope everything and declares no permission, so a personal token its person narrowed falls into no entry of the choice";

                continue;
            }
            $fallsInto = $entriesOf($declared);
            $changes = $declared->method !== 'GET';
            if (count($fallsInto) !== 1 || $fallsInto[0]->area() !== $permission->area() || $fallsInto[0]->changes() !== $changes) {
                $findings[] = "{$declared->operationId}: is open to a personal token and does not fall into exactly the one entry of a personal token's choice its permission's area and its method give";

                continue;
            }
            $reached[$fallsInto[0]->value] = true;
            if (TokenChoice::needsRolePowers($permission)) {
                $reached[TokenScope::RolePowers->value] = true;
            }
        }
        foreach ($everyRoute ? $entries : [] as $entry) {
            if (! isset($reached[$entry->value])) {
                $findings[] = "the entry {$entry->value} of a personal token's choice includes no operation";
            }
        }

        return $findings;
    }

    /**
     * The census of what a personal token is shut out of (API-18, PRM-14): a personal token is
     * its person's own sign-in, so every operation that asks a permission takes the scope everything, unless
     * it is first-party, declares the one closure ({@see ChangesCredentials}), or is an operation of a link's
     * token or a hand-over's alone. An operation whose answer
     * carries a value marked `#[\SensitiveParameter]` (a secret that works on its own), or that changes how
     * the caller's own person signs in (an act on their own sign-in that is not a read), declares the closure
     * or is on {@see self::openToCredentials()} with its reason. And the catalogue of scopes holds everything,
     * the entries of a personal token's choice, and the scopes of a token issued for one record, a link's and
     * a hand-over's, and nothing else.
     *
     * @param  OperationDeclarations  $operations  Reads each operation.
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function credentialFindings(OperationDeclarations $operations, array $routes): array
    {
        $findings = [];
        foreach (TokenScope::cases() as $scope) {
            if ($scope !== TokenScope::Everything && ! $scope->issuedForOneRecord() && ! $scope->isChoice()) {
                $findings[] = "the scope {$scope->value} is neither everything, an entry of a personal token's choice, nor the scope of a token issued for one record, a link's or a hand-over's";
            }
        }
        $open = self::openToCredentials();
        foreach ($routes as $route) {
            if (! $operations->isOperation($route)) {
                continue;
            }
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                // What it does not declare whole is a finding of its own.
                continue;
            }
            if ($declared->isPublic()) {
                continue;
            }
            $closed = $declared->credentialChange !== null;
            // An operation of a link's token or a hand-over's alone acts on that token's one record, which no
            // person's token is issued for.
            $ofOneRecord = array_filter($declared->scopes, static fn (TokenScope $scope): bool => ! $scope->issuedForOneRecord()) === [];
            if (! $declared->firstParty && ! $closed && ! $ofOneRecord && ! in_array(TokenScope::Everything, $declared->scopes, true)) {
                $findings[] = "{$declared->operationId}: asks a permission and is neither first-party nor closed to a personal token, and does not take the scope everything, which a personal token carries";
            }
            if ($closed || isset($open[$declared->operationId])) {
                continue;
            }
            $secret = self::respondsWithSecret($declared->controller);
            if ($secret !== null) {
                $findings[] = "{$declared->operationId}: its answer {$secret} carries a value marked SensitiveParameter, and it neither declares ChangesCredentials nor is on the list of operations open to a personal token and a key with its reason";
            }
            if (in_array($declared->permission, [Permission::MembersSignInMineCreate, Permission::MembersSignInMineDelete, Permission::MembersSignInMineEdit, Permission::MembersSignInMineRequestReauthentication, Permission::MembersPersonalTokenMineCreate], true) && $declared->method !== 'GET') {
                $findings[] = "{$declared->operationId}: acts on the caller's own sign-in, and it neither declares ChangesCredentials nor is on the list of operations open to a personal token and a key with its reason";
            }
        }

        return $findings;
    }

    /**
     * What is wrong with which operations keep idempotency (API-4): a POST that makes a record, by its reason for no
     * tag or by its 201, keeps idempotency, unless it is first-party, whose operations take no key; and an operation
     * whose answer carries a value marked `#[\SensitiveParameter]`, a secret shown once, keeps none, since a kept
     * answer would hold a working secret to give again. An operation of {@see self::withoutIdempotencyKey()} keeps none.
     *
     * @param  OperationDeclarations  $operations  Reads each operation.
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function idempotencyFindings(OperationDeclarations $operations, array $routes): array
    {
        $findings = [];
        foreach ($routes as $route) {
            if (! $operations->isOperation($route)) {
                continue;
            }
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            $secret = self::respondsWithSecret($declared->controller);
            if ($secret !== null && $declared->takesIdempotencyKey) {
                $findings[] = "{$declared->operationId}: keeps idempotency, and its answer {$secret} carries a value marked SensitiveParameter, a secret shown once, which a kept answer would hold";
            }
            $excepted = array_key_exists($declared->operationId, self::withoutIdempotencyKey());
            if ($excepted && $declared->takesIdempotencyKey) {
                $findings[] = "{$declared->operationId}: keeps idempotency, though it is on the list of operations that take no key";
            }
            $makesRecord = $declared->noIfMatch === NoIfMatch::MakesRecord || $declared->responseStatus === 201;
            if ($declared->method === 'POST' && $makesRecord && ! $declared->firstParty && $secret === null && ! $excepted && ! $declared->takesIdempotencyKey) {
                $findings[] = "{$declared->operationId}: makes a record and does not keep idempotency, so a second press makes a second one";
            }
        }

        return $findings;
    }

    /** The PUTs that make the record at the address their name gives, and so take no tag as a record made and take the verb of making. */
    public const array PUTS_THAT_MAKE = ['uploadHardwareRelease', 'addDocumentFile'];

    /** The first word of the id of each method the rule of ids holds by its method alone. */
    public const array METHOD_WORDS = ['PATCH' => 'change', 'PUT' => 'set'];

    /** The first words no id begins with: the HTTP methods' and the guide's own, and `batch`. */
    public const array BARRED_WORDS = ['get', 'update', 'delete', 'patch', 'put', 'batch'];

    /** The first words a DELETE's id begins with, by what becomes of the record: gone, kept retired, a credential revoked, ended and kept, or a part cleared. */
    public const array DELETE_WORDS = ['remove', 'retire', 'revoke', 'end', 'clear'];

    /** The methods whose ids the rule of ids holds. */
    public const array ID_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * What is wrong with operations' ids (the coding standards, **Names, answers and lists**): a PATCH's begins `change`, and a PUT's `set`, but for a PUT that
     * makes a record, by name; a DELETE's begins with one of {@see DELETE_WORDS}; a custom method's begins with the first word of its path's verb; and
     * none begins with a barred word.
     *
     * @param  OperationDeclarations  $operations  Reads each operation.
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function idFindings(OperationDeclarations $operations, array $routes): array
    {
        $findings = [];
        foreach ($routes as $route) {
            if (! $operations->isOperation($route)) {
                continue;
            }
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            if (! in_array($declared->method, self::ID_METHODS, true)) {
                continue;
            }
            $first = self::firstWord($declared->operationId);
            if ($declared->method === 'DELETE' && ! in_array($first, self::DELETE_WORDS, true)) {
                $findings[] = "{$declared->operationId}: the id of a DELETE begins ".implode(', ', self::DELETE_WORDS);
            }
            $verb = RoutePermission::verbOf($declared->method, $declared->path);
            $wanted = $verb !== null ? self::firstWord($verb->value) : (in_array($declared->operationId, self::PUTS_THAT_MAKE, true) ? null : (self::METHOD_WORDS[$declared->method] ?? null));
            if ($wanted !== null && $first !== $wanted) {
                $findings[] = $verb !== null
                    ? "{$declared->operationId}: a custom method's id begins with the first word of its path's verb {$verb->value}, {$wanted}"
                    : "{$declared->operationId}: the id of a {$declared->method} begins {$wanted}";
            }
            if (in_array($first, self::BARRED_WORDS, true)) {
                $findings[] = "{$declared->operationId}: no id begins {$first}";
            }
        }

        return $findings;
    }

    /** The POSTs to a collection that answer neither 201 nor 202, each with its reason: a census that only shrinks. */
    public const array POSTS_LET_THROUGH = [
        'addMembershipPerson' => 'It gives a child a place on the plan, or sends an adult an invitation, and answers the membership: a person\'s place is no row of an invitation, so its row waits on the project lead\'s word.',
        'receiveIncomingWebhook' => 'It answers the company that sent the call, which takes any success as received: 200, with the plugin\'s short text or an empty body.',
        'signPurchaseAgreement' => 'It makes a signature and answers the purchase it is part of with 200. Seen and not decided (N6).',
        'signSignatureRequestAgreement' => 'It makes a signature and answers the signature request with 200. Seen and not decided (N6).',
    ];

    /**
     * What is wrong with what writes take and answer (the coding standards, **Names, answers and lists**): a POST that ends on a
     * collection, no verb after it, answers 201 with the row it made or 202 for work begun, but for a first-party step of signing in
     * and {@see POSTS_LET_THROUGH}; and a DELETE takes nothing but its address, so its form request declares no field but one marked
     * {@see SecretInput}, or a purchase's secret, which is its credential (PAY-2).
     *
     * @param  OperationDeclarations  $operations  Reads each operation.
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function statusFindings(OperationDeclarations $operations, array $routes): array
    {
        $findings = [];
        foreach ($routes as $route) {
            if (! $operations->isOperation($route)) {
                continue;
            }
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            $segments = explode('/', $declared->path);
            $last = (string) end($segments);
            $toCollection = $declared->method === 'POST' && ! str_starts_with($last, '{') && Verb::tryFrom($last) === null;
            if ($toCollection && ! $declared->firstParty && ! isset(self::POSTS_LET_THROUGH[$declared->operationId]) && ! in_array($declared->responseStatus, [201, 202], true)) {
                $findings[] = "{$declared->operationId}: a POST to the collection {$last} answers 201 with the row it made, or 202";
            }
            if ($declared->method === 'DELETE') {
                $invoke = new \ReflectionMethod($declared->controller, '__invoke');
                $secrets = [...self::secretFields($invoke), ...(is_a((string) self::requestClass($invoke), PurchaseSecretRequest::class, true) ? ['secret'] : [])];
                foreach (array_diff(self::requestFields($invoke), $secrets) as $field) {
                    $findings[] = "{$declared->operationId}: a DELETE takes nothing but its address, and its request declares the field {$field}";
                }
            }
        }

        return $findings;
    }

    /**
     * The fields a controller's form request marks {@see SecretInput}.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     * @return list<string>
     */
    private static function secretFields(\ReflectionMethod $invoke): array
    {
        $request = self::requestClass($invoke);

        return $request === null ? [] : array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->field, (new \ReflectionClass($request))->getAttributes(SecretInput::class));
    }

    /**
     * The form request a controller takes, if it takes one.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     * @return ?class-string<ApiRequest>
     */
    private static function requestClass(\ReflectionMethod $invoke): ?string
    {
        foreach ($invoke->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && is_a($type->getName(), ApiRequest::class, true)) {
                return $type->getName();
            }
        }

        return null;
    }

    /**
     * The first word of a lowerCamelCase name.
     *
     * @param  string  $name  The name.
     */
    private static function firstWord(string $name): string
    {
        return preg_match('/^[a-z]+/', $name, $match) === 1 ? $match[0] : '';
    }

    /**
     * What is wrong with the reasons writes give for taking no tag (API-26): each stands only where it is true.
     * A record made is a POST, or a PUT that makes the record its address names, by name; a member of a set is a
     * POST that ends on the set, or a PUT or a DELETE that ends on the member's id; a write safe to repeat is no
     * PATCH; a write that names no record has a path with no id and no `current`; an act on the caller's own
     * credential has its caller alone for its built-in key, or is first-party; and a value where the last write wins is set by
     * a PUT, a PATCH or a DELETE.
     *
     * @param  OperationDeclarations  $operations  Reads each operation.
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function noTagFindings(OperationDeclarations $operations, array $routes): array
    {
        $findings = [];
        foreach ($routes as $route) {
            if (! $operations->isOperation($route)) {
                continue;
            }
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            $reason = $declared->noIfMatch;
            if ($reason === null) {
                continue;
            }
            $segments = explode('/', $declared->path);
            $last = (string) end($segments);
            $endsOnId = str_starts_with($last, '{');
            $true = match ($reason) {
                NoIfMatch::MakesRecord => $declared->method === 'POST' || ($declared->method === 'PUT' && in_array($declared->operationId, self::PUTS_THAT_MAKE, true)),
                NoIfMatch::SetMember => ($declared->method === 'POST' && ! $endsOnId && Verb::tryFrom($last) === null) || (in_array($declared->method, ['PUT', 'DELETE'], true) && $endsOnId),
                NoIfMatch::SafeToRepeat => $declared->method !== 'PATCH',
                NoIfMatch::NamesNoRecord => ! str_contains($declared->path, '{') && ! in_array('current', $segments, true),
                NoIfMatch::OwnCredential => $declared->firstParty || $declared->builtInAlone,
                NoIfMatch::LastWriteWins => in_array($declared->method, ['PUT', 'PATCH', 'DELETE'], true),
            };
            if (! $true) {
                $findings[] = "{$declared->operationId}: takes no tag as {$reason->value}, which is not true of a {$declared->method} of {$declared->path}";
            }
        }

        return $findings;
    }

    /**
     * What is wrong with the census of the operations that serve no key alone ({@see KeyCensus},
     * PRM-14): an operation that declares {@see NoKeyYet} with no row of `C2` or `D`; a row of
     * `C2` or `D` whose operation does not declare it, or is not served at all; a fact whose operation declares
     * it, or whose permission a role gives; a row whose file is not there; and more rows of a type than its
     * limit, so that the table only shrinks.
     *
     * @param  list<Route>  $routes  The routes.
     * @param  list<array{string, string, string}>  $rows  The census.
     * @param  array<string, int>  $limits  The most rows of each type.
     * @return list<string>
     */
    public function keyCensusFindings(array $routes, array $rows = KeyCensus::ROWS, array $limits = KeyCensus::LIMITS): array
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $declaring = [];
        $permissions = [];
        foreach ($routes as $route) {
            $operationId = $operations->operationId($route);
            if ($operationId === null) {
                continue;
            }
            try {
                $permissions[$operationId] = $operations->read($route)->permission;
            } catch (\LogicException) {
                continue;
            }
            if (in_array(NoKeyYet::class, array_filter($route->middleware(), 'is_string'), true)) {
                $declaring[$operationId] = true;
            }
        }
        $findings = [];
        $counted = [];
        $rowed = [];
        foreach ($rows as [$operationId, $file, $type]) {
            $counted[$type] = ($counted[$type] ?? 0) + 1;
            if (! is_file(base_path($file))) {
                $findings[] = "the census row of {$operationId} names {$file}, which is not there";
            }
            if (! array_key_exists($operationId, $permissions)) {
                $findings[] = "the census row of {$operationId} names no operation the server serves";

                continue;
            }
            if ($type === 'fact') {
                $permission = $permissions[$operationId];
                if ($permission !== null && in_array($permission, GrantedPermissions::listGrantableToRoles(), true)) {
                    $findings[] = "{$operationId}: its census row is a fact, and a role gives {$permission->value}, so a key may hold it";
                }
                if (isset($declaring[$operationId])) {
                    $findings[] = "{$operationId}: its census row is a fact, and it declares NoKeyYet, which no key reaches";
                }

                continue;
            }
            $rowed[$operationId] = true;
            if (! isset($declaring[$operationId])) {
                $findings[] = "{$operationId}: no longer declares NoKeyYet, so its census row goes";
            }
        }
        foreach (array_keys($declaring) as $operationId) {
            if (! isset($rowed[$operationId])) {
                $findings[] = "{$operationId}: declares NoKeyYet and is not in the census, which only shrinks";
            }
        }
        foreach ($counted as $type => $count) {
            if ($count > ($limits[$type] ?? 0)) {
                $findings[] = "the census holds {$count} rows of {$type}, more than the {$limits[$type]} it may: a row is never added";
            }
        }

        return $findings;
    }

    /**
     * What is wrong with how writes declare the record's version tag (API-26): a write, any
     * method but GET, that declares neither form of {@see RequireIfMatch}; and `of` a name that is a parameter
     * of its path with no record's answer registered, or that is neither a parameter of its path nor a record's
     * registered name.
     *
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    public function ifMatchFindings(array $routes): array
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $paths = $this->app->make(PathRecords::class);
        $findings = [];
        foreach ($routes as $route) {
            $operationId = $operations->operationId($route);
            if ($operationId === null || in_array('GET', $route->methods(), true)) {
                continue;
            }
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            $of = $declared->ifMatchOf;
            if ($of === null) {
                if ($declared->noIfMatch === null) {
                    $findings[] = "{$operationId}: declares neither RequireIfMatch::of nor RequireIfMatch::none";
                }

                continue;
            }
            if ($paths->hasResource($of)) {
                continue;
            }
            $findings[] = in_array($of, $route->parameterNames(), true)
                ? "{$operationId}: declares RequireIfMatch of {$of}, and no record's answer is registered for it"
                : "{$operationId}: declares RequireIfMatch of {$of}, which is neither a parameter of its path nor a record's registered name";
        }

        return $findings;
    }

    /** What a row of the permission catalogue says of its key, where it sits in the grid and its built-in holders. */
    public const array PERMISSION_PLACE = ['area', 'group', 'resource', 'action', 'verb', 'words', 'sentence', 'meaning', 'row', 'column', 'tick', 'builtIn', 'builtInFor'];

    /** The marks a row of the permission catalogue may carry beside its place. No mark keeps a permission from a key (PRM-14): `relationshipsUnder18` names the relationships of a mine key that hold only while the person is under 18. */
    public const array PERMISSION_MARKS = ['grantedInGoodStanding', 'mayBeLimitedTo', 'relationshipsUnder18'];

    /**
     * What a committed contract says that keeps a key from what its permissions allow
     * (PRM-14, API-10, API-22): an operation that asks a permission, is neither first-party nor closed to
     * delegated credentials, and does not list a key alone in its security; and a row of the permission
     * catalogue that carries a mark beside its place ({@see PERMISSION_PLACE}) that is not one of {@see PERMISSION_MARKS},
     * such as a mark that a permission is for a person only. A mark added to the catalogue is added to
     * that list, and is a review point.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    public static function keyFindings(array $contract): array
    {
        $findings = [];
        /** @var array<string, array<string, mixed>> $paths */
        $paths = $contract['paths'] ?? [];
        foreach ($paths as $path => $operations) {
            foreach ($operations as $operation) {
                if (! is_array($operation) || ! isset($operation['operationId'])) {
                    continue;
                }
                /** @var list<mixed> $security */
                $security = $operation['security'] ?? [];
                $public = in_array([], $security, true);
                if ($public || isset($operation['x-firstParty']) || isset($operation['x-credentialChange'])) {
                    continue;
                }
                if (! in_array(['integrationKey' => []], $security, true)) {
                    $findings[] = "{$operation['operationId']}: asks a permission and is neither first-party nor closed to delegated credentials, and its security does not list a key alone";
                }
            }
        }
        /** @var array<string, array<string, mixed>> $permissions */
        $permissions = $contract['x-catalogues']['permissions'] ?? [];
        foreach ($permissions as $key => $entry) {
            foreach (array_diff(array_keys($entry), [...self::PERMISSION_PLACE, ...self::PERMISSION_MARKS]) as $mark) {
                $findings[] = "the permission {$key} carries the mark {$mark}, which is no mark the catalogue may carry: no mark keeps a permission from a key";
            }
        }

        return $findings;
    }

    /**
     * Where an operation's answer carries a value marked `#[\SensitiveParameter]` anywhere in it, not at its
     * top alone: each class its `__invoke` declares it returns, in PHP's type or its doc comment's
     * (`Page<CalendarFeedUrl>`), and each class one of those takes in its constructor, by PHP's type or
     * the doc comment's (`list<CalendarFeedUrl>`), followed down to the parameter that carries the mark.
     * Below the class answered, a class's parameter counts only where the class shows it. Null where nothing
     * does. Only the application's own classes and the tests' are followed.
     *
     * @param  string  $controller  The operation's controller, which the walk has found is a class.
     * @return ?string The class answered, and the classes it was found through, such as `Outer, through Inner`.
     */
    private static function respondsWithSecret(string $controller): ?string
    {
        if (! method_exists($controller, '__invoke')) {
            return null;
        }
        $invoke = new \ReflectionMethod($controller, '__invoke');
        $types = new DeclaredTypes;
        $seen = [];
        foreach (self::classesDeclared($types, $invoke->getReturnType(), $types->returned($invoke), $invoke->getDeclaringClass()) as $class) {
            $path = self::secretPath($types, $class, true, $seen);
            if ($path !== null) {
                return implode(', through ', array_map(class_basename(...), $path));
            }
        }

        return null;
    }

    /**
     * The classes from the first that carries a value marked `#[\SensitiveParameter]` in its constructor down
     * to the one whose parameter carries it; null where none of them does.
     *
     * @param  DeclaredTypes  $types  Reads doc comments.
     * @param  class-string  $class  The class.
     * @param  bool  $top  Whether it is the class answered, every parameter of whose counts, and not one inside it,
     *                     whose parameters count only where it shows them.
     * @param  array<string, true>  $seen  The classes already followed, so a class that holds itself ends.
     * @return ?non-empty-list<string>
     */
    private static function secretPath(DeclaredTypes $types, string $class, bool $top, array &$seen): ?array
    {
        if (isset($seen[$class])) {
            return null;
        }
        $seen[$class] = true;
        $constructor = (new \ReflectionClass($class))->getConstructor();
        if ($constructor === null) {
            return null;
        }
        // Below the answer itself, a value a class keeps to itself (a promoted property that is not public,
        // such as the key a stored file is read with) is no part of what is answered.
        $shown = array_values(array_filter(
            $constructor->getParameters(),
            static fn (\ReflectionParameter $parameter): bool => $top || ! $parameter->isPromoted() || (new \ReflectionProperty($class, $parameter->getName()))->isPublic(),
        ));
        foreach ($shown as $parameter) {
            if ($parameter->getAttributes(\SensitiveParameter::class) !== []) {
                return [$class];
            }
        }
        foreach ($shown as $parameter) {
            $documented = $types->parameter($constructor, $parameter->getName())['type'] ?? null;
            foreach (self::classesDeclared($types, $parameter->getType(), $documented, $constructor->getDeclaringClass()) as $inner) {
                $path = self::secretPath($types, $inner, false, $seen);
                if ($path !== null) {
                    return [$class, ...$path];
                }
            }
        }

        return null;
    }

    /**
     * The application's and the tests' classes a PHP type and a doc comment's type name, the arguments of a
     * doc type (`list<X>`, `Page<X>`) included.
     *
     * @param  DeclaredTypes  $types  Reads doc comments.
     * @param  ?\ReflectionType  $type  PHP's type.
     * @param  ?string  $documented  The doc comment's type, as written; null where it gives none.
     * @param  \ReflectionClass<covariant object>  $context  The class whose file the doc comment is in.
     * @return list<class-string>
     */
    private static function classesDeclared(DeclaredTypes $types, ?\ReflectionType $type, ?string $documented, \ReflectionClass $context): array
    {
        $names = [];
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
            if ($one instanceof \ReflectionNamedType && ! $one->isBuiltin()) {
                $names[] = $one->getName();
            }
        }
        if ($documented !== null) {
            try {
                $pending = $types->parse($documented, $context);
            } catch (\InvalidArgumentException) {
                $pending = [];
            }
            while ($pending !== []) {
                $docType = array_shift($pending);
                $names[] = $docType->name;
                foreach ($docType->arguments as $argument) {
                    $pending = [...$pending, ...$argument];
                }
            }
        }
        $classes = [];
        foreach (array_unique($names) as $name) {
            $name = ltrim($name, '\\');
            if ((str_starts_with($name, 'App\\') || str_starts_with($name, 'Tests\\')) && class_exists($name)) {
                $classes[] = $name;
            }
        }

        return $classes;
    }

    /**
     * The census of what a list's filters read (API-5, SEC-10): every filter of a list,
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
     * The lists that answer `items` and no page, each with its reason: a lookup a protection caps answers its cap
     * and no cursor. A census that only shrinks.
     */
    public const array CAPPED_LOOKUPS = [
        'listSessionRegistrationMatches' => 'A check-in tablet finds a person by a typed name, five at most (HW-11): a cursor would page through the roster.',
    ];

    /**
     * What is wrong with the lists among some routes (API-5): an operation whose id begins `list` answers a page
     * of a list, which carries `nextCursor`, and takes the page's fields; an operation that answers such a
     * page has an id that begins `list`; and a GET that answers `items` answers a page, but for the lookups
     * of {@see CAPPED_LOOKUPS}.
     *
     * @param  OperationDeclarations  $operations  Reads each operation.
     * @param  list<Route>  $routes  The routes.
     * @return list<string>
     */
    private function pageFindings(OperationDeclarations $operations, array $routes): array
    {
        $findings = [];
        foreach ($routes as $route) {
            try {
                $declared = $operations->read($route);
            } catch (\LogicException) {
                continue;
            }
            if (! class_exists($declared->controller) || ! method_exists($declared->controller, '__invoke')) {
                continue;
            }
            $invoke = new \ReflectionMethod($declared->controller, '__invoke');
            $page = self::respondsWithPage($invoke);
            $named = str_starts_with($declared->operationId, 'list');
            $capped = isset(self::CAPPED_LOOKUPS[$declared->operationId]);
            if ($declared->method === 'GET' && ! $page && ! $capped && self::respondsWithItems($invoke)) {
                $findings[] = "{$declared->operationId}: it answers items, and no page of a list with nextCursor";
            }
            if ($named && ! $page && ! $capped) {
                $findings[] = "{$declared->operationId}: its id begins list, and it answers no page of a list with nextCursor";
            }
            if ($page && ! $named) {
                $findings[] = "{$declared->operationId}: it answers a page of a list, and its id does not begin list";
            }
            if ($page && array_diff(ContractFrame::PAGE_PARAMETERS, self::requestFields($invoke)) !== []) {
                $findings[] = "{$declared->operationId}: it answers a page of a list, and its request does not take the page's fields ".implode(', ', ContractFrame::PAGE_PARAMETERS);
            }
        }

        return $findings;
    }

    /**
     * Whether an operation answers a class of its own that holds `items`.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     */
    private static function respondsWithItems(\ReflectionMethod $invoke): bool
    {
        $returned = $invoke->getReturnType();
        $types = $returned instanceof \ReflectionUnionType ? $returned->getTypes() : [$returned];
        foreach ($types as $type) {
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            if ($name !== null && class_exists($name) && property_exists($name, 'items')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an operation answers a page of a list: a {@see Page}, or a class of its own with `items` and
     * `nextCursor`.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     */
    private static function respondsWithPage(\ReflectionMethod $invoke): bool
    {
        $returned = $invoke->getReturnType();
        $types = $returned instanceof \ReflectionUnionType ? $returned->getTypes() : [$returned];
        foreach ($types as $type) {
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            if ($name !== null && ($name === Page::class || (class_exists($name) && property_exists($name, 'items') && property_exists($name, 'nextCursor')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields an operation's form request takes, by their keys as its rules write them; none where it takes no
     * form request.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     * @return list<string>
     */
    private static function requestFields(\ReflectionMethod $invoke): array
    {
        foreach ($invoke->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && is_a($type->getName(), ApiRequest::class, true)) {
                return array_map('strval', array_keys((new \ReflectionClass($type->getName()))->newInstanceWithoutConstructor()->rules()));
            }
        }

        return [];
    }

    /**
     * Every list and neighbors read among some routes, by its operation's id: the filters its request
     * takes, the page's fields, `sort` and, for a neighbors read, its place aside, those of them it declares with {@see Filter}, and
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
            if ($request === null || ! self::respondsWithList($invoke)) {
                continue;
            }
            $reflection = new \ReflectionClass($request);
            $rules = $reflection->newInstanceWithoutConstructor()->rules();
            $setAside = [...ContractFrame::PAGE_PARAMETERS, ListFilterSchemas::SORT, ...(self::respondsWithNeighbors($invoke) ? [ListFilterSchemas::PLACE] : [])];
            $fields = array_values(array_filter(array_map('strval', array_keys($rules)),
                static fn (string $field): bool => ! str_contains($field, '.') && ! in_array($field, $setAside, true)));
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
     * Whether an operation answers a record's neighbors: {@see ListNeighbors}.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     */
    private static function respondsWithNeighbors(\ReflectionMethod $invoke): bool
    {
        $returned = $invoke->getReturnType();
        $types = $returned instanceof \ReflectionUnionType ? $returned->getTypes() : [$returned];
        foreach ($types as $type) {
            if ($type instanceof \ReflectionNamedType && $type->getName() === ListNeighbors::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an operation answers a list or a record's neighbors in one: a {@see Page}, a class with
     * `items`, or {@see ListNeighbors}.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     */
    private static function respondsWithList(\ReflectionMethod $invoke): bool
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
     * What is wrong with the includes of the reads among some routes (API-25): only a GET of one
     * record, by its id or as `current`, or of the one part a record has (its path that record's and one segment more, answering no list),
     * takes `include`; a list include is continued by a list under its read's path, or for the read of a part
     * under the path of the record that has it, or by a list of every record of its type that declares each filter the
     * include names to keep it to the record ({@see KeptByFilter}), that asks the same permission, reauthentication and scopes as
     * the include; and the private classes of the person that list names are asked of the caller by the read
     * or by the include, which names none its list does not.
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
        $filters = null;
        foreach ($byId as $id => $declared) {
            $reads = in_array($id, $includes->reads(), true);
            if (! $reads && ! self::requestTakesInclude($declared->controller)) {
                continue;
            }
            $ofRecord = preg_match('/(\{[^}]+\}|\/current)$/', $declared->path) === 1;
            $ofPart = ! $ofRecord && preg_match('/\{[^}]+\}\/[A-Za-z]+$/', $declared->path) === 1 && ! self::respondsWithList(new \ReflectionMethod($declared->controller, '__invoke'));
            if ($declared->method !== 'GET' || (! $ofRecord && ! $ofPart)) {
                $findings[] = "{$id}: takes include, and only a GET of one record does";
            }
            // A list of a part's include goes on under the record that has the part, as its own lists are.
            $under = $ofPart ? substr($declared->path, 0, (int) strrpos($declared->path, '/')) : $declared->path;
            foreach ($reads ? $includes->of($id) : [] as $include) {
                $name = (string) $include->name()->value;
                $continuedBy = $include->getListOperationId();
                if ($continuedBy === null) {
                    continue;
                }
                $list = $byId[$continuedBy] ?? null;
                // Or a list of every record of its type, which the include keeps to the record by filters it names and the list declares.
                $kept = $include instanceof KeptByFilter ? $include->getListFilters() : [];
                $filtered = $list !== null && $kept !== [] && preg_match('#^/?(api/v\d+/)?[A-Za-z]+$#', $list->path) === 1 && array_diff($kept, ($filters ??= $this->listFilters($routes))[$continuedBy]['declared'] ?? []) === [];
                if ($list === null || $list->method !== 'GET' || ! str_starts_with($continuedBy, 'list') || (! str_starts_with($list->path, $under.'/') && ! $filtered)) {
                    $findings[] = "{$id}: its include {$name} is continued by {$continuedBy}, which is not a list under its path";

                    continue;
                }
                $scopes = array_map(static fn (TokenScope $scope): string => $scope->value, $include->scopes());
                $listScopes = array_map(static fn (TokenScope $scope): string => $scope->value, $list->scopes);
                sort($scopes);
                sort($listScopes);
                if ($list->permissions() !== $include->permissions() || $list->reauthentication !== $include->reauthentication() || $scopes !== $listScopes) {
                    $findings[] = "{$id}: its include {$name} asks another permission, reauthentication or scopes than {$continuedBy}, which continues it";
                }
                $class = $include->getVisibilityClass();
                $asked = [...$declared->pathPersonClasses, ...($class === null ? [] : [$class])];
                if (($class !== null && ! in_array($class, $list->pathPersonClasses, true)) || array_diff(array_map(static fn (VisibilityClass $needed): string => $needed->value, $list->pathPersonClasses), array_map(static fn (VisibilityClass $needed): string => $needed->value, $asked)) !== []) {
                    $findings[] = "{$id}: its include {$name} names another private class of the person than {$continuedBy}, which continues it";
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
     * Whether an operation passes the census: it is given no person by its path; or it names that person; or its permission reaches another's record by nothing but the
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
                && is_a($type->getName(), Person::class, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a permission is held for a record by the relationship own alone: no role holds it, so no
     * maker holds it for every record and no key is given it (PRM-12), and no relationship but own gives it.
     *
     * @param  Permission  $permission  The permission.
     */
    private static function ownAlone(Permission $permission): bool
    {
        return ! $permission->isGrantable() && $permission->builtInRelationships() === [Relationship::Own];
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
            'readPluginNeighbors state' => 'The same as the list\'s: a plugin\'s state is a part of its settings, and a plugin\'s place in a list asked for one state is read among the plugins whose settings the caller may see alone (ADM-1).',
            'listPluginSettingChoices list' => 'It names which of the plugin\'s lists is read from its company (INT-17), as a path would; it filters on no field of a row.',
            'listPluginSettingChoices search' => 'It narrows the names the plugin\'s company gives, every one of which the caller may see under the plugin\'s settings.',
            'listSearchGroups resultLimit' => 'It says how many lines each group answers, as a page\'s limit does, and filters on no field.',
            'listSavedViews mine' => 'It asks for the caller\'s own views alone, by who the caller is, and reads no field of a view.',
            'listDocuments programId' => 'Which documents a program carries is no secret: the program\'s read answers them to every reader of it (CNT-2, CNT-7), and the list keeps to the documents the caller may read before it is paged.',
            'listDocuments certificationId' => 'Which documents a certification carries is no secret: the certification\'s read answers them to every reader of it (CNT-2, CNT-7), and the list keeps to the documents the caller may read before it is paged.',
            'readDocumentNeighbors programId' => 'The same as the list\'s: which documents a program carries is no secret, and a document\'s place is read among the documents the caller may read alone (CNT-7, ADM-1).',
            'readDocumentNeighbors certificationId' => 'The same as the list\'s: which documents a certification carries is no secret, and a document\'s place is read among the documents the caller may read alone (CNT-7, ADM-1).',
            'listItems programId' => 'Which Store items a program lists is no secret: the program\'s read answers them to every reader of it (EVT-45), and the filter is no protection and is not meant as one (SVC-13).',
            'readItemNeighbors programId' => 'The same as the list\'s: which Store items a program lists is no secret, and an item\'s place is read among the items the list gives the caller alone (EVT-45, ADM-1).',
            'listPaymentPlugins use' => 'It names the column of the payment settings a checkout asks, which the public list answers to anyone for each column, and filters on no field of a row (PAY-4).',
        ];
    }

    /**
     * The POSTs that make a record and take no idempotency key, each with its reason (API-4). An operation added
     * here is a review point.
     *
     * @return array<string, string> The operation's id to its reason.
     */
    public static function withoutIdempotencyKey(): array
    {
        return [
            'assignAccessCard' => 'The store of kept answers fingerprints a body with a plain hash, and a card\'s number is short enough to be found from it by hashing every number there could be, though card numbers are otherwise held only under a keyed hash.',
        ];
    }

    /**
     * The operations open to a personal token and a key alone whose answer carries a secret that works on its
     * own, or that act on the caller's own sign-in, each with its reason (PRM-14): what a
     * leaked credential could do with each, and why that is no change of how its person signs in and makes
     * no credential that outlasts revoking it. An operation added here is a review point.
     *
     * @return array<string, string> The operation's id to its reason.
     */
    public static function openToCredentials(): array
    {
        $ends = 'It ends a credential and makes none: a leaked token or key that calls it does no more than revoking would.';
        $proves = 'It proves who the person signing in at a frontend is, and changes no password, sign-in address, factor, token or key.';

        return [
            'revokeCurrentToken' => $ends,
            'endSignInSession' => $ends,
            'endAllSignInSessions' => $ends,
            'revokePersonalToken' => $ends,
            'requestReauthentication' => 'It asks the person to prove who they are again on the sign-in pages, which a script cannot do and a personal token does not need, and changes nothing.',
            'beginReauthentication' => $proves,
            'answerReauthentication' => $proves,
            'sendReauthenticationLink' => $proves,
            'answerReauthenticationByLink' => $proves,
            'openReauthenticationLink' => $proves,
            'beginSecondFactorAgain' => $proves,
            'giveSecondFactorAgain' => $proves,
            'registerClient' => 'A client\'s secret lets an outside program ask people to sign in to it, and gives it nothing until a person does; removing the client ends it.',
            'resetCalendarFeedUrl' => 'A calendar feed\'s secret reads the person\'s own calendar alone and signs nobody in; making a new one ends the old.',
            'addWebhookSubscription' => 'A subscription\'s secret signs what is sent to an outside service the admin names, and signs nobody in; removing the subscription ends it.',
            'changeWebhookSubscription' => 'A subscription\'s new secret signs what is sent to an outside service the admin names, and signs nobody in; removing the subscription ends it.',
            'listWebhookSubscriptions' => 'A subscription carries its secret only in the answer of the write that made it; a list leaves it out.',
            'readWebhookSubscription' => 'A subscription carries its secret only in the answer of the write that made it; a read leaves it out.',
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
            'readWebsiteDirectoryEntry' => 'The website directory shows a listed member to every member in good standing, who may see no one\'s name by a role, so the website directory itself decides whom it gives (DIR-1 to DIR-4).',
            'readWebsiteDirectoryPhoto' => 'The website directory shows a listed member\'s photo to every member in good standing, who may see no one\'s name by a role, so the website directory itself decides whose photo it gives (DIR-1 to DIR-4).',
            'changeSavedView' => 'A saved view is reached only by the person who saved it, by the relationship own, so the step for records answers anyone else\'s view as not found and its maker always sees their own name.',
            'readSessionWaitlistEntry' => 'A place on a waitlist may be an address\'s alone, with no person to name: it is reached by its person through own, by its own link, or by a role that manages events, and the person it holds is given only where the caller may see their name (EVT-31).',
            'endSessionWaitlistEntry' => 'A place on a waitlist may be an address\'s alone, with no person to name: it is reached by its person through own, by its own link, or by a role that manages events, and the person it holds is given only where the caller may see their name (EVT-31).',
            'acceptWaitlistOffer' => 'A place on a waitlist may be an address\'s alone, with no person to name: it is reached by its person through own, by its own link, or by a role that manages events, and the person it holds is given only where the caller may see their name (EVT-31).',
            'readPersonCalendarFeed' => 'A calendar program cannot sign in, so a person\'s private feed is public and its credential is the secret in its address: a person whose secret the call does not hold is answered as an id that names nobody, and the feed gives no field of the person (EVT-14, API-23).',
            'setRegistrationNoShow' => 'A class\'s roster names each person registered to whoever takes its attendance, an instructor of the class among them, who may see no one\'s name by a role, so the roster itself decides whom it gives; the registration is reached as a record of its class (EVT-9, EVT-11).',
            'clearRegistrationNoShow' => 'A class\'s roster names each person registered to whoever takes its attendance, an instructor of the class among them, who may see no one\'s name by a role, so the roster itself decides whom it gives; the registration is reached as a record of its class (EVT-9, EVT-11).',
            'clearRegistrationCompletion' => 'A class\'s roster names each person registered to whoever takes its attendance, an instructor of the class among them, who may see no one\'s name by a role, so the roster itself decides whom it gives; the registration is reached as a record of its class (EVT-9, EVT-11).',
            'removeSavedView' => 'A saved view is reached only by the person who saved it, by the relationship own, so the step for records answers anyone else\'s view as not found and its maker always sees their own name.',
            'readRegistrationPhoto' => 'A class\'s roster shows each person confirmed with their photo to the class\'s instructor, who may see no one\'s name by a role, so the registration\'s reach decides whose photo it gives: an admin who reads the roster or an instructor of that class, for a registration confirmed (POR-12, MEM-13).',
            'readSessionInstructorPhoto' => 'A class\'s page shows the photo each instructor gave to everyone who may read the class whole, signed in or not, so the event decides whose photo it gives: a person who teaches it (EVT-11, MEM-13).',
            'readFeedbackReport' => 'A feedback report is what a person typed about the system, and the permission to view feedback reports shows it whole, its sender\'s name with it, to whoever holds that permission, whatever else they may see of the sender (ADM-19).',
            'readFeedbackReportNeighbors' => 'A feedback report is what a person typed about the system, and the permission to view feedback reports shows it whole, its sender\'s name with it, to whoever holds that permission, whatever else they may see of the sender (ADM-19).',
            'readFeedbackReportScreenshot' => 'A feedback report is what a person typed about the system, and the permission to view feedback reports shows it whole, its sender\'s name with it, to whoever holds that permission, whatever else they may see of the sender (ADM-19).',
            'readFeedbackReportVideo' => 'A feedback report is what a person typed about the system, and the permission to view feedback reports shows it whole, its sender\'s name with it, to whoever holds that permission, whatever else they may see of the sender (ADM-19).',
            'closeFeedbackReport' => 'A feedback report is what a person typed about the system, and the permission to view feedback reports shows it whole, its sender\'s name with it, to whoever holds that permission, whatever else they may see of the sender (ADM-19).',
            'reopenFeedbackReport' => 'A feedback report is what a person typed about the system, and the permission to view feedback reports shows it whole, its sender\'s name with it, to whoever holds that permission, whatever else they may see of the sender (ADM-19).',
            'removeFeedbackReport' => 'A feedback report is what a person typed about the system, and the permission to view feedback reports shows it whole, its sender\'s name with it, to whoever holds that permission, whatever else they may see of the sender (ADM-19).',
        ];
    }
}
