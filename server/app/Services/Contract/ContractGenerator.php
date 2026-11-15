<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Contract\SchemaRegistry;
use App\Support\Contract\SignInPages;
use Illuminate\Routing\Route;

/**
 * Writes the API contract from the code (docs/design.md API-1, D153, D171, R45): every operation of the
 * given routes, as {@see OperationDescriber} reads it, inside the {@see ContractFrame}, with the
 * catalogues and the sign-in pages as the two root blocks, and the calls the server makes to outside
 * addresses, as their parts declare them ({@see OutgoingWebhooks}), as the `webhooks` block: every one
 * declared, each of a tag of the frame and with an operation id of its own. Only a contract of some
 * routes, made so on purpose, carries just the webhooks of the tags its operations carry.
 *
 * The order is fixed, so the same code always gives the same bytes: paths by their tag's place in the
 * frame and then by path, methods as GET, PUT, POST, PATCH, DELETE, and every component by name. Each
 * problem found on the way is gathered, and the generator stops with all of them at once. A path
 * parameter is written into `components.parameters` under its own name, so one named like a shared
 * parameter of the frame (`cursor`, `limit`) is a problem: it would replace the one every list refers to.
 * So are two paths that are equal once their parameters' names are taken out, which OpenAPI holds to be
 * one path that a client cannot tell apart.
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
     */
    public function __construct(
        private OperationDeclarations $declarations,
        private OperationDescriber $describer,
        private CatalogueBlock $catalogues,
        private OutgoingWebhooks $webhooks,
        private TypeSchemas $types,
    ) {}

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
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $tagOrder = array_flip(array_keys($frame->tags));
        $problems = [];
        $described = [];
        $ids = [];
        $shapes = [];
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
        }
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
            $catalogues = $this->catalogues->block();
        } catch (ContractError $error) {
            $problems = [...$problems, ...$error->problems];
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        return $this->document($catalogues, $described, $frame, $registry, $tagOrder, $webhooks);
    }

    /**
     * The document around the operations.
     *
     * @param  array<string, mixed>  $catalogues  The root block `x-catalogues`.
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @param  ContractFrame  $frame  What is not an operation.
     * @param  SchemaRegistry  $registry  The named schemas.
     * @param  array<string, int>  $tagOrder  Each tag's place.
     * @param  array<string, array<string, mixed>>  $webhooks  The `webhooks` block, by name; none leaves it out.
     * @return array<string, mixed>
     */
    private function document(array $catalogues, array $described, ContractFrame $frame, SchemaRegistry $registry, array $tagOrder, array $webhooks): array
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
        foreach ($frame->tags as $name => $description) {
            if (isset($usedTags[$name])) {
                $tags[] = ['name' => $name, 'description' => $description];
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
                'schemas' => $registry->all(),
            ],
        ];
    }
}
