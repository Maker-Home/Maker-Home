<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Contracts\Includes\RecordInclude;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Contract\SchemaRegistry;
use App\Support\Contract\SignInPages;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Writes the API contract from the code (API-1, API-25): every operation of the given routes, as
 * {@see OperationDescriber} reads it, inside the {@see ContractFrame}, with the catalogues and the sign-in
 * pages as the two root blocks and the calls the server makes to outside addresses
 * ({@see OutgoingWebhooks}) as the `webhooks` block.
 *
 * The order is fixed, so the same code always gives the same bytes: paths by their tag's place in the
 * frame and then by path, methods as GET, PUT, POST, PATCH, DELETE, and every component by name. Each
 * problem found on the way is gathered, and the generator stops with all of them at once: a tag that is
 * not the frame's, an operation id given twice, a path parameter named like a shared parameter of the
 * frame (`cursor`, `limit`), which would replace the one every list refers to, two paths that are equal
 * once their parameters' names are taken out, which OpenAPI holds to be one path that a client cannot
 * tell apart, a case of an include enum that no part added, a list include whose operation is not among
 * the routes, a read with includes that takes no `include`, and an operation that takes `include` and has
 * no includes. A read's `x-includable` is written from the includes added for it ({@see RecordIncludes}):
 * each include by name in the order of its enum with its type, permission, reauthentication, scopes and
 * largest number of statements, and for a list its size and the operation that goes on from it; the
 * record's schema of its includes, `<record>Included`, is written with the record ({@see TypeSchemas}),
 * and what each list's filters and orders ask of a caller on its query fields from what its form request
 * declares ({@see ListFilterSchemas}); each write's `x-ifMatch` names the read that gives the tag it takes
 * ({@see TagReads}); and each record's example is composed from the examples its classes declare
 * ({@see ComposedExamples}). It stops, too, at a JSON body taken or a record answered with no example, and
 * at a property that says nothing of what it holds ({@see UndocumentedSchemas}). Only a contract of some
 * routes, made so on purpose, carries just the webhooks of the tags its operations carry and none of the
 * catalogues of the permissions.
 */
final readonly class ContractGenerator
{
    /** The order of methods within a path. */
    private const array METHODS = ['get', 'put', 'post', 'patch', 'delete'];

    /**
     * @param  OperationDeclarations  $declarations  Says which routes are operations.
     * @param  OperationDescriber  $describer  Writes each operation.
     * @param  CatalogueBlock  $catalogues  Writes `x-catalogues`.
     * @param  OutgoingWebhooks  $webhooks  The calls the server makes to outside addresses.
     * @param  TypeSchemas  $types  Writes each webhook's body.
     * @param  RecordIncludes  $includes  Every read's includes.
     * @param  ListFilterSchemas  $filters  Writes what each list's filters and orders ask.
     * @param  PermissionCatalogue  $permissions  Gathers the permissions the operations declare.
     * @param  TagReads  $tagReads  Writes the read that gives each tag a write takes.
     * @param  Router  $router  The application's routes, against which a contract of a part is told from the whole.
     * @param  ComposedExamples  $examples  Composes each record's example.
     */
    public function __construct(
        private OperationDeclarations $declarations,
        private OperationDescriber $describer,
        private CatalogueBlock $catalogues,
        private OutgoingWebhooks $webhooks,
        private TypeSchemas $types,
        private RecordIncludes $includes,
        private ListFilterSchemas $filters,
        private PermissionCatalogue $permissions,
        private TagReads $tagReads,
        private Router $router,
        private ComposedExamples $examples,
    ) {}

    /**
     * What each operation among some routes declares, in the routes' order.
     *
     * @param  iterable<Route>  $routes  The routes; those that are not operations are passed over.
     * @return list<OperationDeclaration>
     *
     * @throws \LogicException When a route does not declare itself whole.
     */
    public function operationsOf(iterable $routes): array
    {
        $operations = [];
        foreach ($routes as $route) {
            if ($this->declarations->isOperation($route)) {
                $operations[] = $this->declarations->read($route);
            }
        }

        return $operations;
    }

    /**
     * Whether some operations are every operation the application's routes declare. Where a route of the
     * application does not declare itself whole they cannot be, and its problem is reported where it is described.
     *
     * @param  list<OperationDeclaration>  $operations  The operations.
     */
    private function isEveryOperation(array $operations): bool
    {
        $given = array_map(static fn (OperationDeclaration $operation): string => $operation->operationId, $operations);
        try {
            $every = $this->operationsOf($this->router->getRoutes()->getRoutes());
        } catch (\LogicException) {
            return false;
        }

        return array_diff(array_map(static fn (OperationDeclaration $operation): string => $operation->operationId, $every), $given) === [];
    }

    /**
     * The contract of the operations among some routes.
     *
     * @param  iterable<Route>  $routes  The routes; those that are not operations are passed over.
     * @param  ContractFrame  $frame  What is not an operation.
     * @param  bool  $everyWebhook  Whether every declared webhook is written, as the contract always does;
     *                              false for a contract of some routes on purpose, which carries the
     *                              webhooks of the tags its operations carry.
     * @return array<string, mixed> The document; an empty JSON object is a `\stdClass`.
     *
     * @throws ContractError Naming every operation and thing that cannot be written.
     */
    public function generate(iterable $routes, ContractFrame $frame, bool $everyWebhook = true): array
    {
        $routes = is_array($routes) ? array_values($routes) : iterator_to_array($routes, false);
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $this->types->personReference($registry);
        $tagOrder = array_flip(array_keys($frame->tags));
        $problems = [];
        $described = [];
        $ids = [];
        $shapes = [];
        $requests = [];
        $wholeRoutes = [];
        foreach ($routes as $route) {
            if (! $this->declarations->isOperation($route)) {
                continue;
            }
            try {
                $operation = $this->describer->describe($route, $registry);
            } catch (ContractError $error) {
                $problems = [...$problems, ...$error->problems];

                continue;
            }
            $label = $this->describer->label($route);
            if (! isset($tagOrder[$operation['tag']])) {
                $problems[] = "{$label}: its tag {$operation['tag']} is not one of the contract frame's tags";
            }
            if (isset($ids[$operation['operationId']])) {
                $problems[] = "{$label}: the operation id {$operation['operationId']} is also {$ids[$operation['operationId']]}";
            }
            $ids[$operation['operationId']] = $label;
            // OpenAPI holds two templates that differ only in a parameter's name to be one path.
            $shape = (string) preg_replace('/\{[^}]*\}/', '{}', $operation['path']);
            if (isset($shapes[$shape]) && $shapes[$shape] !== $operation['path']) {
                $problems[] = "{$label}: its path {$operation['path']} is the path {$shapes[$shape]} but for a parameter's name; give one of them a path of its own shape";
            }
            $shapes[$shape] ??= $operation['path'];
            foreach (array_keys(array_intersect_key($operation['pathParameters'], ContractFrame::PARAMETERS)) as $shared) {
                $problems[] = "{$label}: the path parameter {$shared} has the name of the shared parameter {$shared}, which every list refers to";
            }
            $described[] = $operation;
            $wholeRoutes[] = $route;
            $requests[$operation['operationId']] = $this->describer->request($route);
        }
        [$described, $includeProblems] = $this->withIncludes($described);
        [$described, $filterProblems] = $this->filters->written($described, $requests, $registry);
        $whole = false;
        if ($everyWebhook) {
            try {
                $whole = count($wholeRoutes) === count(array_filter($routes, $this->declarations->isOperation(...))) && $this->isEveryOperation($this->operationsOf($wholeRoutes));
            } catch (\LogicException) {
                // A route that does not declare itself whole is a problem of its own, gathered where it is described.
            }
        }
        [$described, $readProblems] = $this->tagReads->written($described, $registry, $whole);
        $problems = [...$problems, ...$includeProblems, ...$filterProblems, ...$readProblems];
        $webhooks = [];
        $writtenTags = array_flip(array_column($described, 'tag'));
        foreach ($this->webhooks->all() as $name => $webhook) {
            if (! $everyWebhook && ! isset($writtenTags[$webhook->tag])) {
                continue;
            }
            if (! isset($tagOrder[$webhook->tag])) {
                $problems[] = "the webhook {$name}: its tag {$webhook->tag} is not one of the contract frame's tags";
            }
            if (isset($ids[$webhook->operationId])) {
                $problems[] = "the webhook {$name}: the operation id {$webhook->operationId} is also {$ids[$webhook->operationId]}";
            }
            $ids[$webhook->operationId] = "the webhook {$name}";
            try {
                $body = $this->types->resource($webhook->body, $registry);
            } catch (ContractError $error) {
                $problems = [...$problems, ...$error->problems];

                continue;
            }
            $parameters = [];
            foreach ($webhook->headers as $header => $declared) {
                $parameters[] = ['name' => $header, 'in' => 'header', 'required' => true, 'description' => $declared['description'], 'schema' => $declared['schema']];
            }
            $webhooks[$name] = ['post' => [
                'tags' => [$webhook->tag],
                'summary' => $webhook->summary,
                'description' => $webhook->description,
                'operationId' => $webhook->operationId,
                'security' => [],
                'parameters' => $parameters,
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $body]]],
                'responses' => ['2XX' => ['description' => $webhook->answered]],
            ]];
        }
        $catalogues = [];
        try {
            // The catalogues of the permissions are gathered from every operation, so a contract of some
            // routes on purpose carries none of them. A contract of a part of the routes with every webhook is
            // held to every rule of the catalogue but those that the whole's routes answer: a key, a resource or
            // a cell the facts name that the part's routes do not declare is no fault of the part. Only the
            // routes described whole are read: each other's problem is already gathered, and every problem is
            // reported at once.
            $permissions = [];
            if ($everyWebhook) {
                $permissions = $this->permissions->catalogues($this->operationsOf($wholeRoutes), $whole);
            }
            $catalogues = $this->catalogues->block($permissions);
        } catch (ContractError $error) {
            $problems = [...$problems, ...$error->problems];
        }
        $schemas = [];
        try {
            $schemas = $this->examples->written($registry);
            $operations = [...array_column($described, 'operation'), ...array_column($webhooks, 'post')];
            $problems = [...$problems, ...UndocumentedSchemas::withoutExample($operations, $schemas), ...UndocumentedSchemas::undescribed($schemas)];
        } catch (ContractError $error) {
            $problems = [...$problems, ...$error->problems];
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        return $this->document($catalogues, $described, $frame, $tagOrder, $webhooks, $schemas);
    }

    /**
     * The operations with each read's includes written in, and the problems found doing it.
     *
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @return array{0: list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>, 1: list<string>}
     */
    private function withIncludes(array $described): array
    {
        $problems = [];
        $byId = [];
        $written = [];
        foreach ($described as $index => $operation) {
            $byId[$operation['operationId']] = $index;
        }
        $reads = $this->includes->reads();
        foreach ($described as $index => $operation) {
            if (self::takesInclude($operation['operation']) && ! in_array($operation['operationId'], $reads, true)) {
                $problems[] = "{$operation['operationId']}: it takes include, and no include is added for it";
            }
        }
        foreach ($reads as $read) {
            if (! isset($byId[$read])) {
                continue;
            }
            $index = $byId[$read];
            $operation = $described[$index]['operation'];
            if (! self::takesInclude($operation)) {
                $problems[] = "{$read}: includes are added for it, and its request takes no include";
            }
            try {
                $includes = $this->includes->of($read);
            } catch (\LogicException $error) {
                $problems[] = "{$read}: {$error->getMessage()}";

                continue;
            }
            $first = $includes[0]->name();
            $added = array_map(static fn (RecordInclude $include): string => (string) $include->name()->value, $includes);
            foreach ($first::cases() as $case) {
                if (! in_array((string) $case->value, $added, true)) {
                    $problems[] = "{$read}: the include {$case->value} of ".$first::class.' is added by no part';
                }
            }
            $includable = [];
            foreach ($includes as $include) {
                $entry = [
                    'type' => $include->getListOperationId() === null ? 'object' : 'list',
                    'permission' => ($include->permissions()[0] ?? null)->value ?? 'public',
                    'reauthentication' => $include->reauthentication()->value,
                    'scopes' => array_map(static fn (\BackedEnum $scope): string => (string) $scope->value, $include->scopes()),
                    'statements' => $include->statements(),
                ];
                $continuedBy = $include->getListOperationId();
                if ($continuedBy !== null) {
                    $entry['size'] = $include->size();
                    $entry['listOperationId'] = $continuedBy;
                    if (! isset($byId[$continuedBy])) {
                        $problems[] = "{$read}: the include {$include->name()->value} is continued by {$continuedBy}, which is not among the operations written";
                    }
                }
                $includable[(string) $include->name()->value] = $entry;
            }
            $placed = [];
            foreach ($operation as $key => $value) {
                if ($key === 'security') {
                    $placed['x-includable'] = $includable;
                }
                $placed[$key] = $value;
            }
            $written[$index] = $placed;
        }
        $with = [];
        foreach ($described as $index => $operation) {
            $with[] = isset($written[$index]) ? [...$operation, 'operation' => $written[$index]] : $operation;
        }

        return [$with, $problems];
    }

    /**
     * Whether an operation takes the query field `include`.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     */
    private static function takesInclude(array $operation): bool
    {
        foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
            if (is_array($parameter) && ($parameter['in'] ?? null) === 'query' && ($parameter['name'] ?? null) === 'include') {
                return true;
            }
        }

        return false;
    }

    /**
     * The document around the operations.
     *
     * @param  array<string, mixed>  $catalogues  The root block `x-catalogues`.
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @param  ContractFrame  $frame  What is not an operation.
     * @param  array<string, int>  $tagOrder  Each tag's place.
     * @param  array<string, array<string, mixed>>  $webhooks  The `webhooks` block, by name; none leaves it out.
     * @param  array<string, array<string, mixed>>  $schemas  The named schemas, with their examples composed.
     * @return array<string, mixed>
     */
    private function document(array $catalogues, array $described, ContractFrame $frame, array $tagOrder, array $webhooks, array $schemas): array
    {
        $paths = [];
        $placeOfPath = [];
        $parameters = ContractFrame::PARAMETERS;
        $usedTags = [];
        foreach ($described as $operation) {
            $path = $operation['path'];
            if (! isset($paths[$path]) && $operation['pathParameters'] !== []) {
                $paths[$path]['parameters'] = array_map(static fn (string $name): array => ['$ref' => '#/components/parameters/'.$name], array_keys($operation['pathParameters']));
            }
            $paths[$path][$operation['method']] = $operation['operation'];
            $placeOfPath[$path] = min($placeOfPath[$path] ?? PHP_INT_MAX, $tagOrder[$operation['tag']] ?? PHP_INT_MAX);
            $usedTags[$operation['tag']] = true;
            foreach ($operation['pathParameters'] as $name => $parameter) {
                $parameters[$name] = $parameter;
            }
        }
        uksort($paths, static fn (string $one, string $other): int => [$placeOfPath[$one], $one] <=> [$placeOfPath[$other], $other]);
        foreach ($paths as $path => $item) {
            $ordered = isset($item['parameters']) ? ['parameters' => $item['parameters']] : [];
            foreach (self::METHODS as $method) {
                if (isset($item[$method])) {
                    $ordered[$method] = $item[$method];
                }
            }
            $paths[$path] = $ordered;
        }
        ksort($parameters, SORT_STRING);

        foreach ($webhooks as $webhook) {
            /** @var array{post: array{tags: list<string>}} $webhook */
            $usedTags[$webhook['post']['tags'][0]] = true;
        }
        $tags = [];
        foreach ($frame->tags as $name => $tag) {
            if (isset($usedTags[$name])) {
                $tags[] = ['name' => $name, 'description' => $tag['description'], 'x-area' => $tag['area']->value, 'x-displayName' => $tag['title']];
            }
        }
        $securitySchemes = ContractFrame::SECURITY_SCHEMES;
        $securitySchemes['personToken']['flows']['authorizationCode']['scopes'] = $this->catalogues->scopeMeanings();
        $headers = ContractFrame::HEADERS;
        $responses = ContractFrame::responses();
        ksort($securitySchemes, SORT_STRING);
        ksort($headers, SORT_STRING);

        $document = [
            'openapi' => ContractFrame::OPENAPI,
            'info' => [...ContractFrame::INFO, 'description' => ContractFrame::description()],
            'servers' => ContractFrame::SERVERS,
            'x-catalogues' => $catalogues,
            'x-signInPages' => SignInPages::PAGES,
            'tags' => $tags,
            'paths' => $paths === [] ? new \stdClass : $paths,
        ];
        if ($webhooks !== []) {
            $document['webhooks'] = $webhooks;
        }

        return [...$document,
            'components' => [
                'securitySchemes' => $securitySchemes,
                'parameters' => $parameters,
                'headers' => $headers,
                'responses' => $responses,
                'schemas' => $schemas,
            ],
        ];
    }
}
