<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Contract\Example;

/**
 * What the contract would show a reader without a sample or without words, at which the generator stops
 * (API-9): a JSON body an operation takes, or a record its answer of success reaches, with no
 * {@see Example}; and a property of a schema that says nothing of what it holds, in its own description
 * or its type's.
 */
final readonly class UndocumentedSchemas
{
    /** Where a schema is named. */
    private const string REF = '#/components/schemas/';

    /**
     * Each JSON body an operation takes, and each record its answer of success reaches, that carries no
     * example: one line for each schema, naming the first operation that reaches it.
     *
     * @param  list<array<array-key, mixed>>  $operations  The operations as written, webhooks among them.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name, with its examples composed.
     * @return list<string>
     */
    public static function withoutExample(array $operations, array $schemas): array
    {
        /** @var array<string, string> $lines */
        $lines = [];
        foreach ($operations as $operation) {
            $id = (string) ($operation['operationId'] ?? '');
            $body = $operation['requestBody']['content']['application/json']['schema'] ?? null;
            if (is_array($body)) {
                $name = self::named($body);
                $examples = $name === null ? ($body['examples'] ?? null) : ($schemas[$name]['examples'] ?? null);
                if ($examples === null) {
                    $lines[$name ?? $id] ??= ($name ?? "the body of {$id}").", taken by {$id}, has no example";
                }
            }
            $reached = [];
            foreach (is_array($operation['responses'] ?? null) ? $operation['responses'] : [] as $status => $response) {
                if (! str_starts_with((string) $status, '2') || ! is_array($response)) {
                    continue;
                }
                foreach (is_array($response['content'] ?? null) ? $response['content'] : [] as $type => $content) {
                    if (str_contains((string) $type, 'json') && is_array($content['schema'] ?? null)) {
                        self::reach($content['schema'], $schemas, $reached);
                    }
                }
            }
            foreach (array_keys($reached) as $name) {
                $schema = $schemas[$name] ?? [];
                if ((($schema['type'] ?? null) === 'object' || isset($schema['properties'])) && ! isset($schema['examples'])) {
                    $lines[$name] ??= "{$name}, answered by {$id}, has no example";
                }
            }
        }
        ksort($lines, SORT_STRING);

        return array_values($lines);
    }

    /**
     * Each property of the schemas, at any depth of an object or of a list's rows written in place, whose
     * schema has no description and refers to no schema that has one.
     *
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     * @return list<string> A line for each, naming it `schema.field`, `[]` for a list's rows.
     */
    public static function undescribed(array $schemas): array
    {
        $paths = [];
        foreach ($schemas as $name => $schema) {
            $paths = [...$paths, ...self::walk($schema, (string) $name, $schemas)];
        }
        sort($paths, SORT_STRING);

        return array_map(static fn (string $path): string => "{$path}: the property says nothing of what it holds, in its own description or its type's", $paths);
    }

    /**
     * The name of the schema a reference names; null for any other schema.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     */
    private static function named(array $schema): ?string
    {
        $reference = $schema['$ref'] ?? null;

        return is_string($reference) && str_starts_with($reference, self::REF) ? substr($reference, strlen(self::REF)) : null;
    }

    /**
     * Every named schema a schema reaches, by name.
     *
     * @param  array<array-key, mixed>  $schema  The schema, or a part of it.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     * @param  array<string, true>  $reached  The names reached so far.
     */
    private static function reach(array $schema, array $schemas, array &$reached): void
    {
        $name = self::named($schema);
        if ($name !== null && ! isset($reached[$name])) {
            $reached[$name] = true;
            self::reach($schemas[$name] ?? [], $schemas, $reached);
        }
        foreach ($schema as $key => $part) {
            if ($key !== 'examples' && is_array($part)) {
                self::reach($part, $schemas, $reached);
            }
        }
    }

    /**
     * The properties of one object with no words, and of the objects written inside it.
     *
     * @param  array<array-key, mixed>  $schema  The object's schema.
     * @param  string  $path  Where it is.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     * @return list<string>
     */
    private static function walk(array $schema, string $path, array $schemas): array
    {
        $paths = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $field => $property) {
            if (! is_array($property)) {
                continue;
            }
            if (! self::described($property, $schemas)) {
                $paths[] = "{$path}.{$field}";
            }
            if (isset($property['properties'])) {
                $paths = [...$paths, ...self::walk($property, "{$path}.{$field}", $schemas)];
            }
            if (is_array($property['items'] ?? null) && isset($property['items']['properties'])) {
                $paths = [...$paths, ...self::walk($property['items'], "{$path}.{$field}.[]", $schemas)];
            }
        }

        return $paths;
    }

    /**
     * Whether a property says what it holds: its own description, or that of the schema it refers to,
     * alone or beside null.
     *
     * @param  array<array-key, mixed>  $property  The property's schema.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     */
    private static function described(array $property, array $schemas): bool
    {
        if (($property['description'] ?? '') !== '') {
            return true;
        }
        $name = self::named($property);
        if ($name !== null) {
            return ($schemas[$name]['description'] ?? '') !== '';
        }
        foreach (is_array($property['oneOf'] ?? null) ? $property['oneOf'] : [] as $one) {
            if (is_array($one) && ($one['type'] ?? null) !== 'null' && self::described($one, $schemas)) {
                return true;
            }
        }

        return false;
    }
}
