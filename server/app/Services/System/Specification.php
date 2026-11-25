<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Services\Contract\ContractFiles;

/**
 * The published specification (docs/design.md API-9): the committed API contract, `api/openapi.json`, as
 * the server serves it to anyone who asks, and as the page a person reads it on. It is the file the
 * contract generator writes and the staleness test holds to the code, so what is served is what the
 * code declares.
 *
 * @phpstan-type Field array{name: string, type: string, required: bool, description: string}
 * @phpstan-type Operation array{method: string, path: string, operationId: string, summary: string, description: string, permission: string, rateLimitClass: string, reauthentication: string, scopes: string, parameters: list<Field>, requestFields: list<Field>, answerFields: list<Field>, statuses: list<array{status: string, description: string, refusals: string}>}
 */
final readonly class Specification
{
    /** The methods of an operation, in the order the page lists them. */
    private const array METHODS = ['get', 'put', 'post', 'patch', 'delete'];

    /**
     * @param  ContractFiles  $files  Where the contract is.
     */
    public function __construct(private ContractFiles $files) {}

    /**
     * The contract's bytes, exactly as committed.
     *
     * @throws \RuntimeException When the file cannot be read.
     */
    public function text(): string
    {
        $text = is_file($this->files->contractPath()) ? file_get_contents($this->files->contractPath()) : false;
        if ($text === false) {
            throw new \RuntimeException('The published contract cannot be read.');
        }

        return $text;
    }

    /**
     * What the page shows: the contract's title, version and description; its operations by tag in the
     * contract's own order, each with what it declares, its parameters, its request's and its answer's
     * fields, and each status it answers with the refusal codes under it; the catalogues with what each
     * entry means; and the sign-in pages.
     *
     * @return array{title: string, version: string, description: string, tags: list<array{name: string, description: string, operations: list<Operation>}>, catalogues: list<array{name: string, entries: list<array{name: string, meaning: string}>}>, signInPages: list<array{name: string, address: string, purpose: string}>}
     *
     * @throws \RuntimeException When the file cannot be read or is not a contract.
     */
    public function outline(): array
    {
        $contract = ContractFiles::decode($this->text());
        $info = is_array($contract['info'] ?? null) ? $contract['info'] : [];
        $tags = [];
        foreach (is_array($contract['tags'] ?? null) ? $contract['tags'] : [] as $tag) {
            if (is_array($tag) && is_string($tag['name'] ?? null)) {
                $tags[$tag['name']] = ['name' => $tag['name'], 'description' => self::textOf($tag['description'] ?? null), 'operations' => []];
            }
        }
        foreach (is_array($contract['paths'] ?? null) ? $contract['paths'] : [] as $path => $item) {
            if (! is_array($item)) {
                continue;
            }
            foreach (self::METHODS as $method) {
                $operation = $item[$method] ?? null;
                if (! is_array($operation)) {
                    continue;
                }
                $tag = is_array($operation['tags'] ?? null) && is_string($operation['tags'][0] ?? null) ? $operation['tags'][0] : '';
                $tags[$tag] ??= ['name' => $tag, 'description' => '', 'operations' => []];
                $scopes = is_array($operation['x-scopes'] ?? null) ? array_filter($operation['x-scopes'], 'is_string') : [];
                $tags[$tag]['operations'][] = [
                    'method' => strtoupper($method),
                    'path' => (string) $path,
                    'operationId' => self::textOf($operation['operationId'] ?? null),
                    'summary' => self::textOf($operation['summary'] ?? null),
                    'description' => self::textOf($operation['description'] ?? null),
                    'permission' => self::permissionOf($operation),
                    'rateLimitClass' => self::textOf($operation['x-rateLimitClass'] ?? null),
                    'reauthentication' => self::textOf($operation['x-reauthentication'] ?? null),
                    'scopes' => $scopes === [] ? 'none' : implode(', ', $scopes),
                    'parameters' => self::parameters($contract, [...self::listOf($item['parameters'] ?? null), ...self::listOf($operation['parameters'] ?? null)]),
                    'requestFields' => self::fields($contract, self::bodySchema($operation['requestBody'] ?? null, $contract)),
                    'answerFields' => self::fields($contract, self::successSchema($contract, $operation['responses'] ?? null)),
                    'statuses' => self::statuses($contract, $operation['responses'] ?? null),
                ];
            }
        }

        return [
            'title' => self::textOf($info['title'] ?? null),
            'version' => self::textOf($info['version'] ?? null),
            'description' => self::textOf($info['description'] ?? null),
            'tags' => array_values(array_filter($tags, static fn (array $tag): bool => $tag['operations'] !== [])),
            'catalogues' => self::catalogues($contract['x-catalogues'] ?? null),
            'signInPages' => self::signInPages($contract['x-signInPages'] ?? null),
        ];
    }

    /**
     * An operation's parameters, each resolved from the components where it is a reference.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  list<mixed>  $parameters  The path item's and the operation's parameters.
     * @return list<Field>
     */
    private static function parameters(array $contract, array $parameters): array
    {
        $found = [];
        foreach ($parameters as $parameter) {
            $parameter = self::resolve($contract, $parameter);
            if (! is_string($parameter['name'] ?? null)) {
                continue;
            }
            $found[] = [
                'name' => $parameter['name'].' ('.self::textOf($parameter['in'] ?? null).')',
                'type' => self::typeOf($contract, $parameter['schema'] ?? null),
                'required' => ($parameter['required'] ?? false) === true,
                'description' => self::textOf($parameter['description'] ?? null),
            ];
        }

        return $found;
    }

    /**
     * The fields of an object schema, resolved from the components.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  ?array<array-key, mixed>  $schema  The schema, or null for none.
     * @return list<Field>
     */
    private static function fields(array $contract, ?array $schema): array
    {
        if ($schema === null) {
            return [];
        }
        $schema = self::resolve($contract, $schema);
        $required = array_filter(self::listOf($schema['required'] ?? null), 'is_string');
        $found = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            $resolved = self::resolve($contract, $property);
            $description = self::textOf(is_array($property) ? ($property['description'] ?? null) : null);
            $found[] = [
                'name' => (string) $name,
                'type' => self::typeOf($contract, $property),
                'required' => in_array((string) $name, $required, true),
                'description' => $description !== '' ? $description : self::textOf($resolved['description'] ?? null),
            ];
        }

        return $found;
    }

    /**
     * The JSON schema of a request body or an answer.
     *
     * @param  scalar|array<array-key, mixed>|null  $body  The requestBody or response object, perhaps a reference.
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @return ?array<array-key, mixed>
     */
    private static function bodySchema(mixed $body, array $contract): ?array
    {
        $body = self::resolve($contract, $body);
        $schema = is_array($body['content'] ?? null) && is_array($body['content']['application/json'] ?? null) ? ($body['content']['application/json']['schema'] ?? null) : null;

        return is_array($schema) ? $schema : null;
    }

    /**
     * The schema of an operation's success answer, if it has a body.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  scalar|array<array-key, mixed>|null  $responses  The operation's responses.
     * @return ?array<array-key, mixed>
     */
    private static function successSchema(array $contract, mixed $responses): ?array
    {
        foreach (is_array($responses) ? $responses : [] as $status => $response) {
            if ((int) $status >= 200 && (int) $status < 300) {
                return self::bodySchema($response, $contract);
            }
        }

        return null;
    }

    /**
     * Each status an operation answers, with what it means and the refusal codes under it.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  scalar|array<array-key, mixed>|null  $responses  The operation's responses.
     * @return list<array{status: string, description: string, refusals: string}>
     */
    private static function statuses(array $contract, mixed $responses): array
    {
        $found = [];
        foreach (is_array($responses) ? $responses : [] as $status => $response) {
            $response = self::resolve($contract, $response);
            $found[] = [
                'status' => (string) $status,
                'description' => self::textOf($response['description'] ?? null),
                'refusals' => implode(', ', array_filter(self::listOf($response['x-refusalCodes'] ?? null), 'is_string')),
            ];
        }

        return $found;
    }

    /**
     * The catalogues, each entry with what it means.
     *
     * @param  scalar|array<array-key, mixed>|null  $catalogues  The contract's `x-catalogues`.
     * @return list<array{name: string, entries: list<array{name: string, meaning: string}>}>
     */
    private static function catalogues(mixed $catalogues): array
    {
        $found = [];
        foreach (is_array($catalogues) ? $catalogues : [] as $name => $catalogue) {
            $entries = [];
            foreach (is_array($catalogue) ? $catalogue : [] as $key => $entry) {
                $entries[] = is_array($entry)
                    ? ['name' => (string) $key, 'meaning' => self::textOf($entry['meaning'] ?? $entry['item'] ?? null)]
                    : ['name' => self::textOf($entry), 'meaning' => ''];
            }
            $found[] = ['name' => (string) $name, 'entries' => $entries];
        }

        return $found;
    }

    /**
     * The sign-in pages, each with its address and what it is for.
     *
     * @param  scalar|array<array-key, mixed>|null  $pages  The contract's `x-signInPages`.
     * @return list<array{name: string, address: string, purpose: string}>
     */
    private static function signInPages(mixed $pages): array
    {
        $found = [];
        foreach (is_array($pages) ? $pages : [] as $name => $page) {
            if (is_array($page)) {
                $found[] = ['name' => (string) $name, 'address' => self::textOf($page['address'] ?? null), 'purpose' => self::textOf($page['purpose'] ?? null)];
            }
        }

        return $found;
    }

    /**
     * A schema's type, as a reader is told it: a named schema by its name, a list by what it holds.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  scalar|array<array-key, mixed>|null  $schema  The schema.
     */
    private static function typeOf(array $contract, mixed $schema): string
    {
        if (! is_array($schema)) {
            return 'any';
        }
        if (is_string($schema['$ref'] ?? null)) {
            $resolved = self::resolve($contract, $schema);
            $name = substr($schema['$ref'], (int) strrpos($schema['$ref'], '/') + 1);
            $type = $resolved['type'] ?? null;

            return $type === 'object' || $type === null ? $name : self::typeOf($contract, $resolved).' ('.$name.')';
        }
        $type = $schema['type'] ?? null;
        $types = is_array($type) ? array_filter($type, 'is_string') : (is_string($type) ? [$type] : []);
        $text = $types === [] ? 'any' : implode(' or ', $types);
        if (in_array('array', $types, true)) {
            $text = str_replace('array', 'list of '.self::typeOf($contract, $schema['items'] ?? null), $text);
        }
        if (is_array($schema['enum'] ?? null)) {
            $text .= ': '.implode(', ', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $schema['enum']));
        }
        if (is_string($schema['format'] ?? null)) {
            $text .= ' ('.$schema['format'].')';
        }

        return $text;
    }

    /**
     * A value of the contract with a reference followed to the component it names.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  scalar|array<array-key, mixed>|null  $value  The value, perhaps `{"$ref": "#/components/..."}`.
     * @return array<array-key, mixed> The value it names, or an empty one when it is not an object.
     */
    private static function resolve(array $contract, mixed $value): array
    {
        for ($hops = 0; is_array($value) && is_string($value['$ref'] ?? null) && $hops < 8; $hops++) {
            $node = $contract;
            foreach (array_slice(explode('/', $value['$ref']), 1) as $segment) {
                $node = is_array($node) ? ($node[$segment] ?? null) : null;
            }
            $value = $node;
        }

        return is_array($value) ? $value : [];
    }

    /**
     * A value of the contract as a list, or nothing.
     *
     * @param  scalar|array<array-key, mixed>|null  $value  A value of the decoded contract.
     * @return list<mixed>
     */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * What an operation asks, as the page prints it: its permission, or `public`; for an operation built in alone,
     * which declares no permission, whom it is built in for, from `x-builtIn`.
     *
     * @param  array<array-key, mixed>  $operation  The operation, decoded.
     */
    private static function permissionOf(array $operation): string
    {
        $permission = self::textOf($operation['x-permission'] ?? null);
        $builtIn = is_array($operation['x-builtIn'] ?? null) ? $operation['x-builtIn'] : [];
        if ($permission !== '' || $builtIn === []) {
            return $permission;
        }
        $for = is_array($builtIn['for'] ?? null) ? array_filter($builtIn['for'], 'is_string') : [];
        $forEach = [];
        foreach (is_array($builtIn['forEach'] ?? null) ? $builtIn['forEach'] : [] as $parameter => $relationship) {
            if (is_string($relationship)) {
                $forEach[] = $relationship.' of '.$parameter;
            }
        }

        return $for !== [] ? 'Built in for '.implode(', ', $for) : ($forEach === [] ? '' : 'Built in for '.implode(' and ', $forEach));
    }

    /**
     * A value of the contract as text, or nothing.
     *
     * @param  scalar|array<array-key, mixed>|null  $value  A value of the decoded contract.
     */
    private static function textOf(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
