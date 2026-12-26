<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * The contract's names of fields follow the standards (API-1): no boolean, a property of a schema at any depth or
 * a query field, begins `is`, since a boolean is named for what it says, as `hasValue` or `secret`.
 */
final class FieldNamesContractTest extends TestCase
{
    public function test_no_boolean_begins_is(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_boolean_that_begins_is_in_a_schema_and_in_a_query(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['components']['schemas']['setting']['properties']['isSecret'] = ['type' => 'boolean'];
        $contract['components']['schemas']['setting']['properties']['issuer'] = ['type' => 'boolean'];
        $contract['components']['schemas']['setting']['properties']['isoDay'] = ['type' => 'string'];
        $contract['paths']['/api/v1/settings']['get']['parameters'][] = ['name' => 'isOpen', 'in' => 'query', 'schema' => ['type' => 'boolean']];

        $this->assertSame([
            'setting.isSecret: a boolean begins is',
            'listSettings ?isOpen: a boolean begins is',
        ], self::findings($contract), 'A name that only begins with the letters, as issuer, is passed by, and so is a value not a boolean.');
    }

    /**
     * What is wrong with the names of a contract: each boolean, a property of a named schema at any depth or a query
     * field of an operation, whose name begins `is` and a capital.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function findings(array $contract): array
    {
        $findings = [];
        foreach ((array) ($contract['components']['schemas'] ?? []) as $name => $schema) {
            foreach (self::properties((array) $schema, (string) $name) as $where => $property) {
                if (self::isBoolean($property) && self::beginsIs(substr($where, (int) strrpos($where, '.') + 1))) {
                    $findings[] = "{$where}: a boolean begins is";
                }
            }
        }
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (! is_array($operation) || ! is_string($operation['operationId'] ?? null)) {
                    continue;
                }
                foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                    if (is_array($parameter) && ($parameter['in'] ?? null) === 'query' && is_string($parameter['name'] ?? null)
                        && self::isBoolean((array) ($parameter['schema'] ?? [])) && self::beginsIs($parameter['name'])) {
                        $findings[] = "{$operation['operationId']} ?{$parameter['name']}: a boolean begins is";
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * Every property of a schema, at any depth, by where it stands: inside an object, an array's items and each
     * schema a composition holds.
     *
     * @param  array<mixed>  $schema  The schema.
     * @param  string  $where  Where it stands.
     * @return array<string, array<mixed>>
     */
    private static function properties(array $schema, string $where): array
    {
        $found = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $found["{$where}.{$name}"] = (array) $property;
            $found = [...$found, ...self::properties((array) $property, "{$where}.{$name}")];
        }
        if (is_array($schema['items'] ?? null)) {
            $found = [...$found, ...self::properties($schema['items'], $where)];
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $composition) {
            foreach ((array) ($schema[$composition] ?? []) as $part) {
                $found = [...$found, ...self::properties((array) $part, $where)];
            }
        }

        return $found;
    }

    /**
     * Whether a schema is a boolean, or a boolean or null.
     *
     * @param  array<mixed>  $schema  The schema.
     */
    private static function isBoolean(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        return $type === 'boolean' || (is_array($type) && in_array('boolean', $type, true));
    }

    /**
     * Whether a name begins `is` and then a capital.
     */
    private static function beginsIs(string $name): bool
    {
        return preg_match('/^is[A-Z]/', $name) === 1;
    }
}
