<?php

declare(strict_types=1);

namespace App\Services\Contract;

/**
 * A contract's operations as a caller depends on them, with wording, examples and order taken out, so two
 * contracts can be compared on what matters: method, path, id, tag, the four declarations, the
 * security, the parameters, the body, and each answer's status, shape and refusal codes (docs/design.md
 * API-1, API-2).
 *
 * A schema is resolved through its references and written as its types (null among them where it may be
 * null), enum values, format, fields, required fields, extra fields, items and visibility. An input also
 * keeps its bounds and pattern, which decide what the server accepts, and its default, which decides what
 * the server does with an input left out. An answer keeps the names of its headers, in lower case. A person's record keeps its
 * required fields like any other: the fields every caller who reaches it sees. `x-ownRecords` is read
 * as true where it is written true and false otherwise, and `x-namesPerson` as the classes it lists,
 * sorted, none where it is not written. `x-builtIn` is whom the operation is built in for: `for`, sorted, and
 * `forEach`, by parameter, each empty where it is not written. `x-includable` is each include by name, without what it costs.
 * A query field's `x-shownWith` is the permissions that let a caller use it, by the value of `sort` they
 * are asked for, or under the empty name for a filter, and is left out where it asks none.
 * The security is each
 * alternative as its schemes' names joined by `+`, the empty name for no credential.
 */
final readonly class CallerView
{
    /** The schema words kept on every schema. */
    private const array KEPT = ['format', 'const', 'x-visibility', 'x-personRecord', 'x-readAlone'];

    /** The schema words kept on an input as well: what the server checks. */
    private const array INPUT_KEPT = ['pattern', 'minLength', 'maxLength', 'minimum', 'maximum', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties', 'default'];

    /** The HTTP methods of operations. */
    private const array METHODS = ['get', 'put', 'post', 'patch', 'delete'];

    /**
     * Every operation of a contract, by `METHOD /path`.
     *
     * @param  array<string, mixed>  $contract  The decoded contract.
     * @return array<string, array<string, mixed>>
     */
    public function operations(array $contract): array
    {
        $operations = [];
        $paths = is_array($contract['paths'] ?? null) ? $contract['paths'] : [];
        foreach ($paths as $path => $item) {
            if (! is_array($item)) {
                continue;
            }
            foreach (self::METHODS as $method) {
                if (is_array($item[$method] ?? null)) {
                    /** @var array<string, mixed> $operation */
                    $operation = $item[$method];
                    /** @var list<mixed> $shared */
                    $shared = is_array($item['parameters'] ?? null) ? $item['parameters'] : [];
                    $operations[strtoupper($method).' '.$path] = $this->operation($contract, $operation, $shared);
                }
            }
        }
        ksort($operations, SORT_STRING);

        return $operations;
    }

    /**
     * Every call the server makes to an outside address that a contract describes in its `webhooks`
     * block, by `WEBHOOK <name> METHOD`, viewed as an operation is, but for its body: the server writes
     * it and checks nothing of it, so it is viewed as an answer is, without the bounds of an input.
     *
     * @param  array<string, mixed>  $contract  The decoded contract.
     * @return array<string, array<string, mixed>>
     */
    public function webhooks(array $contract): array
    {
        $webhooks = [];
        foreach (is_array($contract['webhooks'] ?? null) ? $contract['webhooks'] : [] as $name => $item) {
            foreach (self::METHODS as $method) {
                if (is_array($item) && is_array($item[$method] ?? null)) {
                    /** @var array<string, mixed> $operation */
                    $operation = $item[$method];
                    $webhooks['WEBHOOK '.$name.' '.strtoupper($method)] = $this->operation($contract, $operation, [], true);
                }
            }
        }
        ksort($webhooks, SORT_STRING);

        return $webhooks;
    }

    /**
     * How an operation is named in a difference.
     *
     * @param  string  $key  Its `METHOD /path`.
     * @param  array<string, mixed>  $view  Its view.
     */
    public static function label(string $key, array $view): string
    {
        return ((string) ($view['operationId'] ?? '?'))." ({$key})";
    }

    /**
     * One operation.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<string, mixed>  $operation  The operation.
     * @param  list<mixed>  $shared  The path's own parameters.
     * @param  bool  $sent  Whether the server sends it to an outside address, so its body is not an input.
     * @return array<string, mixed>
     */
    private function operation(array $contract, array $operation, array $shared, bool $sent = false): array
    {
        $scopes = is_array($operation['x-scopes'] ?? null) ? array_values($operation['x-scopes']) : null;
        if ($scopes !== null) {
            sort($scopes);
        }
        $parameters = [];
        foreach ([...$shared, ...(is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [])] as $parameter) {
            $parameter = $this->resolve($contract, $parameter);
            $in = (string) ($parameter['in'] ?? '');
            $name = (string) ($parameter['name'] ?? '');
            /** @var array<string, mixed> $schema */
            $schema = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : [];
            $view = [
                'required' => ($parameter['required'] ?? false) === true,
                'schema' => $this->schema($contract, $schema, true),
            ];
            $shownWith = self::shownWith($parameter['x-shownWith'] ?? null);
            if ($shownWith !== []) {
                $view['x-shownWith'] = $shownWith;
            }
            $parameters[$in.':'.($in === 'header' ? strtolower($name) : $name)] = $view;
        }
        ksort($parameters, SORT_STRING);

        return [
            'operationId' => $operation['operationId'] ?? null,
            'tag' => is_array($operation['tags'] ?? null) ? ($operation['tags'][0] ?? null) : null,
            'x-permission' => $operation['x-permission'] ?? null,
            'x-rateLimitClass' => $operation['x-rateLimitClass'] ?? null,
            'x-countsMarkedResponses' => ($operation['x-countsMarkedResponses'] ?? false) === true,
            'x-reauthentication' => $operation['x-reauthentication'] ?? null,
            'x-scopes' => $scopes,
            'x-ownRecords' => ($operation['x-ownRecords'] ?? false) === true,
            'x-namesPerson' => self::classList(is_array($operation['x-namesPerson'] ?? null) ? $operation['x-namesPerson'] : []),
            'x-builtIn' => self::builtIn(is_array($operation['x-builtIn'] ?? null) ? $operation['x-builtIn'] : []),
            'x-includable' => self::includable($operation['x-includable'] ?? null),
            'security' => $this->security($operation['security'] ?? null),
            'parameters' => $parameters,
            'body' => $this->body($contract, $operation['requestBody'] ?? null, ! $sent),
            'responses' => $this->responses($contract, is_array($operation['responses'] ?? null) ? $operation['responses'] : []),
        ];
    }

    /**
     * A read's includes as a caller depends on them, by name: each one's type, permission, reauthentication
     * and scopes, sorted, and for a list its size and the operation that goes on from it. What it costs
     * is not among them. None where the read takes none.
     *
     * @param  array<mixed>|scalar|null  $written  The operation's `x-includable`.
     * @return array<string, array<string, mixed>>
     */
    private static function includable(mixed $written): array
    {
        $includes = [];
        foreach (is_array($written) ? $written : [] as $name => $include) {
            if (! is_array($include)) {
                continue;
            }
            $scopes = is_array($include['scopes'] ?? null) ? array_values(array_map('strval', $include['scopes'])) : [];
            sort($scopes);
            $includes[(string) $name] = [
                'type' => $include['type'] ?? null,
                'permission' => $include['permission'] ?? null,
                'reauthentication' => $include['reauthentication'] ?? null,
                'scopes' => $scopes,
                'size' => $include['size'] ?? null,
                'listOperationId' => $include['listOperationId'] ?? null,
            ];
        }
        ksort($includes, SORT_STRING);

        return $includes;
    }

    /**
     * The body an operation takes, if any.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<mixed>|scalar|null  $body  The request body.
     * @param  bool  $input  Whether a caller sends it to the server, which checks its bounds.
     * @return ?array<string, mixed>
     */
    private function body(array $contract, mixed $body, bool $input = true): ?array
    {
        if (! is_array($body)) {
            return null;
        }
        $body = $this->resolve($contract, $body);
        $content = is_array($body['content'] ?? null) ? $body['content'] : [];
        $types = array_map('strval', array_keys($content));
        sort($types);
        $first = $content[$types[0] ?? ''] ?? [];

        return [
            'required' => ($body['required'] ?? false) === true,
            'content' => $types,
            'opaque' => is_array($first) && ($first['x-opaqueBody'] ?? false) === true,
            'schema' => is_array($first) && is_array($first['schema'] ?? null) ? $this->schema($contract, $first['schema'], $input) : null,
        ];
    }

    /**
     * An operation's answers, by status.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<mixed>  $responses  The responses.
     * @return array<string, array<string, mixed>>
     */
    private function responses(array $contract, array $responses): array
    {
        $views = [];
        foreach ($responses as $status => $response) {
            $response = $this->resolve($contract, $response);
            $content = is_array($response['content'] ?? null) ? $response['content'] : [];
            $types = array_map('strval', array_keys($content));
            sort($types);
            $first = $content['application/json'] ?? ($content[$types[0] ?? ''] ?? []);
            $headers = array_map(static fn (int|string $name): string => strtolower((string) $name), array_keys(is_array($response['headers'] ?? null) ? $response['headers'] : []));
            sort($headers);
            $view = ['content' => $types, 'headers' => $headers];
            $view['schema'] = is_array($first) && is_array($first['schema'] ?? null) ? $this->schema($contract, $first['schema'], false) : null;
            if (is_array($response['x-refusalCodes'] ?? null)) {
                $codes = array_map('strval', $response['x-refusalCodes']);
                sort($codes);
                $view['refusalCodes'] = $codes;
            }
            $views[(string) $status] = $view;
        }
        ksort($views, SORT_STRING);

        return $views;
    }

    /**
     * A schema as a caller depends on it.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<mixed>  $schema  The schema.
     * @param  bool  $input  Whether it describes what a caller sends.
     * @param  list<string>  $seen  The named schemas being resolved, which stop a cycle.
     * @return array<string, mixed>
     */
    public function schema(array $contract, array $schema, bool $input, array $seen = []): array
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $name = substr($schema['$ref'], strrpos($schema['$ref'], '/') + 1);
            if (in_array($name, $seen, true)) {
                return ['ref' => $name];
            }
            $named = $contract['components']['schemas'][$name] ?? null;
            $resolved = is_array($named) ? $named : ['missing' => $name];

            return $this->schema($contract, [...$resolved, ...array_diff_key($schema, ['$ref' => true])], $input, [...$seen, $name]);
        }
        if (is_array($schema['oneOf'] ?? null)) {
            $alternatives = array_values($schema['oneOf']);
            $nullable = in_array(['type' => 'null'], $alternatives, true);
            $others = array_values(array_filter($alternatives, static fn (mixed $alternative): bool => $alternative !== ['type' => 'null']));
            $rest = array_diff_key($schema, ['oneOf' => true]);
            if (count($others) === 1 && is_array($others[0])) {
                $view = $this->schema($contract, [...$others[0], ...$rest], $input, $seen);
                if ($nullable) {
                    $view['type'] = $this->withNull(is_array($view['type'] ?? null) ? $view['type'] : ['any']);
                    if (is_array($view['enum'] ?? null) && ! in_array(null, $view['enum'], true)) {
                        // A value that may be null takes null as one of its values, as an inline enum writes it.
                        $values = [...$view['enum'], null];
                        usort($values, static fn (mixed $one, mixed $other): int => json_encode($one) <=> json_encode($other));
                        $view['enum'] = $values;
                    }
                }

                return $view;
            }

            return ['oneOf' => array_map(fn (mixed $alternative): array => $this->schema($contract, is_array($alternative) ? $alternative : [], $input, $seen), $alternatives)];
        }
        $view = [];
        $types = isset($schema['type']) ? (is_array($schema['type']) ? array_map('strval', $schema['type']) : [(string) $schema['type']]) : [];
        if ($types === []) {
            $types = isset($schema['properties']) || isset($schema['additionalProperties']) ? ['object'] : (isset($schema['items']) ? ['array'] : ['any']);
        }
        sort($types);
        $view['type'] = $types;
        if (is_array($schema['enum'] ?? null)) {
            $values = array_values($schema['enum']);
            usort($values, static fn (mixed $one, mixed $other): int => json_encode($one) <=> json_encode($other));
            $view['enum'] = $values;
        }
        foreach ($input ? [...self::KEPT, ...self::INPUT_KEPT] : self::KEPT as $word) {
            if (array_key_exists($word, $schema)) {
                $view[$word] = $schema[$word];
            }
        }
        if (is_array($schema['items'] ?? null)) {
            $view['items'] = $this->schema($contract, $schema['items'], $input, $seen);
        }
        if (in_array('object', $types, true)) {
            $view += $this->objectView($contract, $schema, $input, $seen);
        }
        if (isset($schema['missing'])) {
            $view['missing'] = $schema['missing'];
        }

        return $view;
    }

    /**
     * The fields of an object schema.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<mixed>  $schema  The schema.
     * @param  bool  $input  Whether it describes what a caller sends.
     * @param  list<string>  $seen  The named schemas being resolved.
     * @return array<string, mixed>
     */
    private function objectView(array $contract, array $schema, bool $input, array $seen): array
    {
        $view = [];
        $properties = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            $properties[(string) $name] = $this->schema($contract, is_array($property) ? $property : [], $input, $seen);
        }
        ksort($properties, SORT_STRING);
        $view['properties'] = $properties;
        $required = is_array($schema['required'] ?? null) ? array_map('strval', $schema['required']) : [];
        sort($required);
        $view['required'] = $required;
        $additional = $schema['additionalProperties'] ?? true;
        $view['additionalProperties'] = is_array($additional) ? $this->schema($contract, $additional, $input, $seen) : $additional;

        return $view;
    }

    /**
     * An operation's security, each alternative as its schemes' names joined by `+`, in order.
     *
     * @param  array<mixed>|scalar|null  $security  The operation's `security`.
     * @return ?list<string> Null when it states none.
     */
    private function security(mixed $security): ?array
    {
        if (! is_array($security)) {
            return null;
        }
        $alternatives = [];
        foreach ($security as $alternative) {
            $names = is_array($alternative) ? array_map('strval', array_keys($alternative)) : [];
            sort($names);
            $alternatives[] = implode('+', $names);
        }
        $alternatives = array_values(array_unique($alternatives));
        sort($alternatives);

        return $alternatives;
    }

    /**
     * A list of types with null among them.
     *
     * @param  array<mixed>  $types  The types.
     * @return list<string>
     */
    private function withNull(array $types): array
    {
        $types = array_values(array_unique([...array_map('strval', $types), 'null']));
        sort($types);

        return $types;
    }

    /**
     * A parameter, body or response, through its reference.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<mixed>|scalar|null  $item  It, or a reference to it.
     * @return array<mixed>
     */
    private function resolve(array $contract, mixed $item): array
    {
        if (! is_array($item)) {
            return [];
        }
        if (isset($item['$ref']) && is_string($item['$ref']) && preg_match('#^\#/components/(\w+)/(.+)$#', $item['$ref'], $match) === 1) {
            $named = $contract['components'][$match[1]][$match[2]] ?? null;

            return is_array($named) ? $named : [];
        }

        return $item;
    }

    /**
     * What a query field's `x-shownWith` asks, as the permissions any one of which lets a caller use it,
     * sorted: under the empty name for a filter, and under each value for `sort`; none where it asks
     * none.
     *
     * @param  array<mixed>|scalar|null  $written  What the contract writes there: a list of keys, a map of each value of `sort` to one, or nothing.
     * @return array<string, list<string>>
     */
    private static function shownWith(mixed $written): array
    {
        $keys = static function (mixed $permissions): array {
            $list = array_values(array_filter(is_array($permissions) ? $permissions : [], 'is_string'));
            sort($list);

            return $list;
        };
        if (! is_array($written)) {
            return [];
        }
        if (array_is_list($written)) {
            $list = $keys($written);

            return $list === [] ? [] : ['' => $list];
        }
        $asked = [];
        foreach ($written as $value => $permissions) {
            $asked[(string) $value] = $keys($permissions);
        }
        ksort($asked, SORT_STRING);

        return $asked;
    }

    /**
     * Whom an operation's `x-builtIn` builds it in for: the holders of `for`, any one of them answered, sorted; and
     * the relationship of `forEach` to each path parameter's record, all at once, by the parameter.
     *
     * @param  array<mixed>  $written  What the contract writes there; empty where it writes nothing.
     * @return array{for: list<string>, forEach: array<string, string>}
     */
    private static function builtIn(array $written): array
    {
        $for = array_values(array_filter(is_array($written['for'] ?? null) ? $written['for'] : [], 'is_string'));
        sort($for);
        $forEach = [];
        foreach (is_array($written['forEach'] ?? null) ? $written['forEach'] : [] as $parameter => $relationship) {
            if (is_string($relationship)) {
                $forEach[(string) $parameter] = $relationship;
            }
        }
        ksort($forEach, SORT_STRING);

        return ['for' => $for, 'forEach' => $forEach];
    }

    /**
     * The classes an operation's `x-namesPerson` lists, sorted; none where it lists none.
     *
     * @param  array<mixed>  $written  What the contract writes there: a list of class names; empty where it writes none.
     * @return list<string>
     */
    private static function classList(array $written): array
    {
        $classes = array_values(array_filter($written, 'is_string'));
        sort($classes);

        return $classes;
    }
}
