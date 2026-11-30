<?php

declare(strict_types=1);

namespace Tests\Support\Api;

/**
 * The fields of an operation's input that name a record by an id, read from the contract (docs/design.md API-1,
 * PRM-15): at any depth of the body's schema, through its named shapes, joined and alternative shapes and lists,
 * each field whose key ends in `Id` or `Ids` or whose value has the pattern of an id, by its full path with `*` for
 * an item of a list. The rule tests over the ids an operation takes walk them from here.
 */
final class BodyIdFields
{
    /** The pattern of an id in the contract. */
    private const string ID_SCHEMA = '/^\^\[(A-Za-z0-9|0-9A-Za-z)\]\{22/';

    /**
     * Every field of an operation's body that names an id, by its full path, to its key's last name.
     *
     * @param  array<array-key, mixed>  $operation  The operation's entry in the contract.
     * @param  array<array-key, mixed>  $components  The contract's named shapes.
     * @return array<string, string>
     */
    public static function ofBody(array $operation, array $components): array
    {
        $ids = [];
        foreach ((array) ($operation['requestBody']['content'] ?? []) as $content) {
            $ids = [...$ids, ...self::ids(is_array($content) && is_array($content['schema'] ?? null) ? $content['schema'] : [], '', $components, [])];
        }

        return $ids;
    }

    /**
     * Every parameter of an operation's query that names an id, by its name.
     *
     * @param  array<array-key, mixed>  $operation  The operation's entry in the contract.
     * @return list<string>
     */
    public static function ofQuery(array $operation): array
    {
        $ids = [];
        foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
            if (! is_array($parameter) || ($parameter['in'] ?? null) !== 'query') {
                continue;
            }
            $name = (string) ($parameter['name'] ?? '');
            $schema = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : [];
            $pattern = (string) ($schema['pattern'] ?? (is_array($schema['items'] ?? null) ? ($schema['items']['pattern'] ?? '') : ''));
            if (preg_match('/Ids?$/', $name) === 1 || preg_match(self::ID_SCHEMA, $pattern) === 1) {
                $ids[] = $name;
            }
        }

        return $ids;
    }

    /**
     * Every field of a schema that names an id, by its full path with `*` for an item of a list, to its key's
     * last name.
     *
     * @param  array<array-key, mixed>  $schema  The schema, decoded.
     * @param  string  $path  The path above it.
     * @param  array<array-key, mixed>  $components  The contract's schemas.
     * @param  list<string>  $seen  The schemas already followed down this path.
     * @return array<string, string>
     */
    private static function ids(array $schema, string $path, array $components, array $seen): array
    {
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $name = substr($ref, (int) strrpos($ref, '/') + 1);

            return in_array($name, $seen, true) || ! is_array($components[$name] ?? null) ? [] : self::ids($components[$name], $path, $components, [...$seen, $name]);
        }
        $ids = [];
        foreach (['allOf', 'oneOf', 'anyOf'] as $joined) {
            foreach ((array) ($schema[$joined] ?? []) as $part) {
                $ids = [...$ids, ...(is_array($part) ? self::ids($part, $path, $components, $seen) : [])];
            }
        }
        $key = $path === '' ? '' : (string) preg_replace('/\.\*$/', '', $path);
        $key = substr($key, (int) strrpos('.'.$key, '.'));
        $isList = isset($schema['items']);
        $pattern = $isList && is_array($schema['items']) ? (string) ($schema['items']['pattern'] ?? '') : (string) ($schema['pattern'] ?? '');
        $named = $key !== '' && (preg_match('/Ids?$/', $key) === 1 || preg_match(self::ID_SCHEMA, $pattern) === 1);
        if ($named) {
            $ids[$path] = $key;
        }
        if ($isList && is_array($schema['items']) && ! $named) {
            $ids = [...$ids, ...self::ids($schema['items'], $path.'.*', $components, $seen)];
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $ids = [...$ids, ...(is_array($property) ? self::ids($property, ($path === '' ? '' : $path.'.').$name, $components, $seen) : [])];
        }

        return $ids;
    }
}
