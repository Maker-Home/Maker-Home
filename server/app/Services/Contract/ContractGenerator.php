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
 * addresses, as their parts declare them ({@see OutgoingWebhooks}), as the `webhooks` block: each one of
 * a tag that an operation written carries, so a contract of some tags carries those tags' webhooks.
 *
 * The order is fixed, so the same code always gives the same bytes: paths by their tag's place in the
 * frame and then by path, methods as GET, PUT, POST, PATCH, DELETE, and every component by name. Each
 * problem found on the way is gathered, and the generator stops with all of them at once.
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
     * @return array<string, mixed> The document; an empty JSON object is a `\stdClass`.
     *
     * @throws ContractError Naming every operation and thing that cannot be written.
     */
    public function generate(iterable $routes, ContractFrame $frame): array
    {
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $tagOrder = array_flip(array_keys($frame->tags));
        $problems = [];
        $described = [];
        $ids = [];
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
            $described[] = $operation;
        }
        $webhooks = [];
        $writtenTags = array_flip(array_column($described, 'tag'));
        foreach ($this->webhooks->all() as $name => $webhook) {
            if (! isset($writtenTags[$webhook->tag])) {
                continue;
            }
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
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        return $this->document($described, $frame, $registry, $tagOrder, $webhooks);
    }

    /**
     * The document around the operations.
     *
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @param  ContractFrame  $frame  What is not an operation.
     * @param  SchemaRegistry  $registry  The named schemas.
     * @param  array<string, int>  $tagOrder  Each tag's place.
     * @param  array<string, array<string, mixed>>  $webhooks  The `webhooks` block, by name; none leaves it out.
     * @return array<string, mixed>
     */
    private function document(array $described, ContractFrame $frame, SchemaRegistry $registry, array $tagOrder, array $webhooks): array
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
        $headers = ContractFrame::HEADERS;
        $responses = ContractFrame::RESPONSES;
        ksort($securitySchemes, SORT_STRING);
        ksort($headers, SORT_STRING);
        ksort($responses, SORT_STRING);

        $document = [
            'openapi' => ContractFrame::OPENAPI,
            'info' => [...ContractFrame::INFO, 'description' => ContractFrame::DESCRIPTION],
            'servers' => ContractFrame::SERVERS,
            'x-catalogues' => $this->catalogues->block(),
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
