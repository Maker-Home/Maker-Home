<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The check that an answer a test scripts is one the contract gives (docs/design.md API-1): many clients
 * build against `api/openapi.json`, so a fake that answers what no server would makes a test pass for a
 * screen that fails against the real API. The scripted transports ask it of every answer as it is
 * scripted, and a test fails at once, naming the operation, for a status the operation does not answer,
 * a refusal code that status does not carry, or a body its schema does not describe: a field missing or
 * not declared, a value of another type, or one outside its list.
 *
 * The body is read with JSON's objects kept, so an empty object and an empty list are told apart. A
 * value the contract leaves free (no type) is not checked. A test of how a screen meets a value a newer
 * server may add to a list (the contract's description says a client ignores one it does not know) asks
 * for the lists to be let grow: the value must still be of its type, and only its list is not checked.
 */
final class ContractAnswers
{
    /** @var ?array<string, mixed> The contract, read once for the run. */
    private static ?array $contract = null;

    /**
     * Fail when the contract does not give this answer to this call.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  string  $json  The answer's body as JSON text; empty for none.
     * @param  bool  $listsMayGrow  Whether a value outside its list of allowed values is let through.
     *
     * @throws \LogicException When it does not.
     */
    public static function assertGiven(string $method, string $path, int $status, string $json, bool $listsMayGrow = false): void
    {
        $problem = self::problem($method, $path, $status, $json, $listsMayGrow);
        if ($problem !== null) {
            throw new \LogicException("The test scripts an answer to {$method} {$path} that the contract does not give: {$problem}");
        }
    }

    /**
     * What is wrong with an answer, if anything.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  int  $status  The status.
     * @param  string  $json  The body as JSON text; empty for none.
     * @param  bool  $listsMayGrow  Whether a value outside its list of allowed values is let through.
     */
    public static function problem(string $method, string $path, int $status, string $json, bool $listsMayGrow = false): ?string
    {
        $operation = self::operation(strtolower($method), $path);
        if ($operation === null) {
            return 'no operation of the contract has this method and path.';
        }
        $responses = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];
        $response = $responses[(string) $status] ?? null;
        if (! is_array($response)) {
            return "{$operation['operationId']} does not answer {$status}; it answers ".implode(', ', array_map('strval', array_keys($responses))).'.';
        }
        $codes = null;
        if (isset($response['$ref']) && is_string($response['$ref'])) {
            $response = self::resolve($response['$ref']);
        }
        if (isset($response['x-refusalCodes']) && is_array($response['x-refusalCodes'])) {
            $codes = $response['x-refusalCodes'];
        }
        $schema = $response['content']['application/json']['schema'] ?? null;
        if (! is_array($schema)) {
            return $json === '' ? null : "{$operation['operationId']} answers {$status} with no body.";
        }
        try {
            $body = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return "{$operation['operationId']} answers {$status} with JSON, and this is not JSON.";
        }
        $fault = self::fault($schema, $body, 'the body', $listsMayGrow);
        if ($fault !== null) {
            return "{$operation['operationId']} {$status}: {$fault}";
        }
        $code = $body instanceof \stdClass && ($body->error ?? null) instanceof \stdClass ? ($body->error->code ?? null) : null;
        if ($codes !== null && ! in_array($code, $codes, true)) {
            return "{$operation['operationId']} answers {$status} with the codes ".implode(', ', array_map('strval', $codes)).', not '.var_export($code, true).'.';
        }

        return null;
    }

    /**
     * The operation the contract has at a method and path: the one whose path names fewest ids where
     * two match, so a fixed segment is preferred.
     *
     * @param  string  $method  The method, in lower case.
     * @param  string  $path  The path.
     * @return ?array<string, mixed>
     */
    private static function operation(string $method, string $path): ?array
    {
        $paths = is_array(self::contract()['paths'] ?? null) ? self::contract()['paths'] : [];
        $found = null;
        $fewest = PHP_INT_MAX;
        foreach ($paths as $template => $item) {
            if (! is_array($item) || ! is_array($item[$method] ?? null)) {
                continue;
            }
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote((string) $template, '#')).'$#';
            $ids = substr_count((string) $template, '{');
            if (preg_match($pattern, $path) === 1 && $ids < $fewest) {
                $found = $item[$method];
                $fewest = $ids;
            }
        }

        return $found;
    }

    /**
     * What in a value its schema does not describe, if anything.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     * @param  string|int|float|bool|list<mixed>|\stdClass|null  $value  The value, decoded with objects kept.
     * @param  string  $where  Where the value is, for the message.
     * @param  bool  $listsMayGrow  Whether a value outside its list of allowed values is let through.
     */
    private static function fault(array $schema, mixed $value, string $where, bool $listsMayGrow = false): ?string
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            return self::fault(self::resolve($schema['$ref']), $value, $where, $listsMayGrow);
        }
        if (is_array($schema['oneOf'] ?? null)) {
            foreach ($schema['oneOf'] as $alternative) {
                if (is_array($alternative) && self::fault($alternative, $value, $where, $listsMayGrow) === null) {
                    return null;
                }
            }

            return "{$where} is none of the forms it may take.";
        }
        if (! isset($schema['type'])) {
            return null;
        }
        $types = is_array($schema['type']) ? $schema['type'] : [$schema['type']];
        if (! in_array(self::typeOf($value), $types, true) && ! (self::typeOf($value) === 'integer' && in_array('number', $types, true))) {
            return "{$where} is ".self::typeOf($value).', where the contract has '.implode(' or ', array_map('strval', $types)).'.';
        }
        if (! $listsMayGrow && isset($schema['enum']) && is_array($schema['enum']) && $value !== null && ! in_array($value, $schema['enum'], true)) {
            return "{$where} is ".var_export($value, true).', which is not one of its values.';
        }
        if ($value instanceof \stdClass) {
            return self::objectFault($schema, $value, $where, $listsMayGrow);
        }
        if (is_array($value) && is_array($schema['items'] ?? null)) {
            foreach ($value as $index => $item) {
                $fault = self::fault($schema['items'], $item, "{$where}[{$index}]", $listsMayGrow);
                if ($fault !== null) {
                    return $fault;
                }
            }
        }

        return null;
    }

    /**
     * What in an object its schema does not describe, if anything.
     *
     * @param  array<array-key, mixed>  $schema  The object's schema.
     * @param  \stdClass  $value  The object.
     * @param  string  $where  Where it is.
     * @param  bool  $listsMayGrow  Whether a value outside its list of allowed values is let through.
     */
    private static function objectFault(array $schema, \stdClass $value, string $where, bool $listsMayGrow): ?string
    {
        $fields = get_object_vars($value);
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $required) {
            if (! array_key_exists((string) $required, $fields)) {
                return "{$where} has no {$required}.";
            }
        }
        $others = $schema['additionalProperties'] ?? true;
        foreach ($fields as $name => $field) {
            $name = (string) $name;
            if (is_array($properties[$name] ?? null)) {
                $fault = self::fault($properties[$name], $field, "{$where}.{$name}", $listsMayGrow);
            } elseif ($others === false) {
                $fault = "{$where} has {$name}, which the contract does not declare.";
            } else {
                $fault = is_array($others) ? self::fault($others, $field, "{$where}.{$name}", $listsMayGrow) : null;
            }
            if ($fault !== null) {
                return $fault;
            }
        }

        return null;
    }

    /**
     * A value's JSON type, as a schema names it.
     *
     * @param  string|int|float|bool|list<mixed>|\stdClass|null  $value  The value, decoded with objects kept.
     */
    private static function typeOf(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            $value instanceof \stdClass => 'object',
            default => 'array',
        };
    }

    /**
     * What a reference inside the contract names.
     *
     * @param  string  $reference  The reference, such as `#/components/schemas/setting`.
     * @return array<array-key, mixed>
     *
     * @throws \LogicException When it names nothing.
     */
    private static function resolve(string $reference): array
    {
        $node = self::contract();
        foreach (explode('/', substr($reference, 2)) as $step) {
            $node = is_array($node) ? ($node[$step] ?? null) : null;
        }

        return is_array($node) ? $node : throw new \LogicException("The contract has nothing at {$reference}.");
    }

    /**
     * One of the contract's catalogues (`x-catalogues`), whole, as the server generates it: a test that
     * scripts a catalogue the API answers scripts the real one.
     *
     * @param  string  $name  The catalogue's name, as `permissions`.
     * @return array<array-key, mixed>
     *
     * @throws \LogicException When the contract has no such catalogue.
     */
    public static function catalogue(string $name): array
    {
        $catalogues = self::contract()['x-catalogues'] ?? null;
        $catalogue = is_array($catalogues) ? ($catalogues[$name] ?? null) : null;

        return is_array($catalogue) ? $catalogue : throw new \LogicException("The contract has no catalogue {$name}.");
    }

    /**
     * The contract, read once.
     *
     * @return array<string, mixed>
     *
     * @throws \LogicException When it cannot be read.
     */
    private static function contract(): array
    {
        if (self::$contract === null) {
            $text = file_get_contents(dirname(__DIR__, 3).'/api/openapi.json');
            $decoded = $text === false ? null : json_decode($text, true);
            if (! is_array($decoded)) {
                throw new \LogicException('The contract, api/openapi.json, cannot be read.');
            }
            /** @var array<string, mixed> $decoded */
            self::$contract = $decoded;
        }

        return self::$contract;
    }
}
