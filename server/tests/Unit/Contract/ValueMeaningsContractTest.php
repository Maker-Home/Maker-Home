<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * Every value of every list of allowed values in the contract has its meaning (API-1, API-9): a list of two values or
 * more, a schema at any depth or a query field, names each value in backquotes in its own words or in the words of
 * the field it stands in, or its words say its values are the keys of a catalogue of `x-catalogues`, and each is one.
 */
final class ValueMeaningsContractTest extends TestCase
{
    public function test_every_allowed_value_has_its_meaning(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_value_with_no_meaning_in_a_schema_a_list_and_a_query(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $properties = &$contract['components']['schemas']['setting']['properties'];
        $properties['shade'] = ['type' => 'string', 'enum' => ['light', 'dark'], 'description' => 'Its shade: `light`, or dark.'];
        $properties['shades'] = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['light', 'dark']], 'description' => 'Its shades: `light` or `dark`.'];
        $properties['scope'] = ['type' => 'string', 'enum' => ['everything', 'nothingAtAll'], 'description' => 'A key from x-catalogues.scopes.'];
        $properties['alone'] = ['type' => ['string', 'null'], 'enum' => ['only', null]];
        unset($properties);
        $contract['paths']['/api/v1/settings']['get']['parameters'][] = ['name' => 'tone', 'in' => 'query', 'description' => 'Only this tone.', 'schema' => ['type' => 'string', 'enum' => ['warm', 'cool']]];

        $this->assertSame([
            'setting.shade: dark has no stated meaning',
            'setting.scope: nothingAtAll has no stated meaning',
            'listSettings ?tone: warm, cool has no stated meaning',
        ], self::findings($contract), 'A list named in the words of the field it stands in passes, and so does a key of the catalogue its words name, and a list of one value.');
    }

    /**
     * Each list of allowed values, a property of a named schema at any depth or a query field, that leaves a value with
     * no stated meaning.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function findings(array $contract): array
    {
        /** @var array<string, mixed> $catalogues */
        $catalogues = is_array($contract['x-catalogues'] ?? null) ? $contract['x-catalogues'] : [];
        $findings = [];
        foreach ((array) ($contract['components']['schemas'] ?? []) as $name => $schema) {
            $findings = [...$findings, ...self::walk((array) $schema, (string) $name, null, $catalogues)];
        }
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (! is_array($operation) || ! is_string($operation['operationId'] ?? null)) {
                    continue;
                }
                foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                    if (is_array($parameter) && is_array($parameter['schema'] ?? null) && is_string($parameter['name'] ?? null)) {
                        $words = is_string($parameter['description'] ?? null) ? $parameter['description'] : null;
                        $findings = [...$findings, ...self::walk($parameter['schema'], "{$operation['operationId']} ?{$parameter['name']}", $words, $catalogues)];
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * The values with no stated meaning in a schema and the schemas inside it.
     *
     * @param  array<mixed>  $schema  The schema.
     * @param  string  $where  Where it stands.
     * @param  ?string  $outer  The words of the field it stands in.
     * @param  array<string, mixed>  $catalogues  The catalogues of `x-catalogues`.
     * @return list<string>
     */
    private static function walk(array $schema, string $where, ?string $outer, array $catalogues): array
    {
        $own = is_string($schema['description'] ?? null) ? $schema['description'] : null;
        $words = ($own ?? '')."\n".($outer ?? '');
        $findings = [];
        $values = array_values(array_filter((array) ($schema['enum'] ?? []), static fn (mixed $value): bool => $value !== null));
        if (count($values) > 1) {
            $keys = [];
            preg_match_all('/x-catalogues\.(\w+)/', $words, $named);
            foreach ($named[1] as $catalogue) {
                $keys = [...$keys, ...array_map('strval', array_keys(is_array($catalogues[$catalogue] ?? null) ? $catalogues[$catalogue] : []))];
            }
            $unnamed = array_values(array_filter($values, static fn (mixed $value): bool => is_scalar($value) && ! str_contains($words, '`'.$value.'`') && ! in_array((string) $value, $keys, true)));
            if ($unnamed !== []) {
                $findings[] = "{$where}: ".implode(', ', array_map(static fn (bool|float|int|string $value): string => (string) $value, $unnamed)).' has no stated meaning';
            }
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $findings = [...$findings, ...self::walk((array) $property, "{$where}.{$name}", null, $catalogues)];
        }
        if (is_array($schema['items'] ?? null)) {
            $findings = [...$findings, ...self::walk($schema['items'], "{$where}[]", $own ?? $outer, $catalogues)];
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $composition) {
            foreach ((array) ($schema[$composition] ?? []) as $part) {
                $findings = [...$findings, ...self::walk((array) $part, $where, $own ?? $outer, $catalogues)];
            }
        }
        if (is_array($schema['additionalProperties'] ?? null)) {
            $findings = [...$findings, ...self::walk($schema['additionalProperties'], "{$where}{}", $own ?? $outer, $catalogues)];
        }

        return $findings;
    }
}
