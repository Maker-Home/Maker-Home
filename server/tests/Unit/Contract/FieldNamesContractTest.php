<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * The contract's names of fields follow the standards (API-1): no boolean, a property of a schema at any depth or
 * a query field, begins `is`, since a boolean is named for what it says, as `hasValue` or `secret`; and no property
 * and no query field is named `status`, since where a record stands in its lifecycle is its `state`, but the
 * glossary's status of a membership and of a person, their four filters, and the health check's, which a monitor
 * reads by the name widely used systems give it; and no name ends in a unit smaller than a second or in minutes, or holds
 * `Hours` before another word, since a duration is kept in seconds, but the page's own measures of a recording and of a
 * request, which the feedback widget keeps in milliseconds.
 */
final class FieldNamesContractTest extends TestCase
{
    public function test_no_boolean_begins_is(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    /** The places that keep the name `status`: the glossary's status of a membership and a person, and the health check's. */
    private const array STATUS_KEPT = [
        'membership.status',
        'person.status',
        'health.status',
        'listPeople ?status',
        'readPersonNeighbors ?status',
        'listMemberships ?status',
        'readMembershipNeighbors ?status',
    ];

    public function test_no_field_is_named_status_but_the_membership_s_the_person_s_and_the_health_check_s(): void
    {
        $this->assertSame([], self::statusFindings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_field_named_status_in_a_schema_and_in_a_query(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['components']['schemas']['setting']['properties']['status'] = ['type' => 'string'];
        $contract['components']['schemas']['setting']['properties']['httpStatus'] = ['type' => 'integer'];
        $contract['paths']['/api/v1/settings']['get']['parameters'][] = ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string']];

        $this->assertSame([
            'setting.status: a field is named status',
            'listSettings ?status: a field is named status',
        ], self::statusFindings($contract), 'A name that only holds the word, as httpStatus, is passed by.');
    }

    /** The places that keep a unit other than seconds: the feedback widget's own measures, in milliseconds. */
    private const array UNIT_KEPT = [
        'feedbackFile.durationMs',
        'feedbackNetworkRequest.durationMs',
    ];

    public function test_no_duration_is_named_in_a_unit_but_seconds_but_the_two_feedback_fields(): void
    {
        $this->assertSame([], self::unitFindings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_field_named_in_another_unit_in_a_schema_and_in_a_query(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['components']['schemas']['setting']['properties']['waitMs'] = ['type' => 'integer'];
        $contract['components']['schemas']['setting']['properties']['holdMinutes'] = ['type' => 'integer'];
        $contract['components']['schemas']['setting']['properties']['closesHoursBefore'] = ['type' => 'integer'];
        $contract['components']['schemas']['setting']['properties']['items'] = ['type' => 'integer'];
        $contract['components']['schemas']['setting']['properties']['openingHours'] = ['type' => 'string'];
        $contract['paths']['/api/v1/settings']['get']['parameters'][] = ['name' => 'lagMillis', 'in' => 'query', 'schema' => ['type' => 'integer']];

        $this->assertSame([
            'setting.waitMs: a field is named in a unit other than seconds',
            'setting.holdMinutes: a field is named in a unit other than seconds',
            'setting.closesHoursBefore: a field is named in a unit other than seconds',
            'listSettings ?lagMillis: a field is named in a unit other than seconds',
        ], self::unitFindings($contract), 'A name that only ends in the letters, as items, is passed by, and so is Hours at the end, as openingHours.');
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
     * Each property of a named schema at any depth, and each query field of an operation, named `status`, but those
     * the standards keep.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function statusFindings(array $contract): array
    {
        $found = [];
        foreach ((array) ($contract['components']['schemas'] ?? []) as $name => $schema) {
            foreach (array_keys(self::properties((array) $schema, (string) $name)) as $where) {
                if (substr($where, (int) strrpos($where, '.') + 1) === 'status') {
                    $found[] = $where;
                }
            }
        }
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (! is_array($operation) || ! is_string($operation['operationId'] ?? null)) {
                    continue;
                }
                foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                    if (is_array($parameter) && ($parameter['in'] ?? null) === 'query' && ($parameter['name'] ?? null) === 'status') {
                        $found[] = "{$operation['operationId']} ?status";
                    }
                }
            }
        }

        return array_values(array_map(
            static fn (string $where): string => "{$where}: a field is named status",
            array_filter(array_unique($found), static fn (string $where): bool => ! in_array($where, self::STATUS_KEPT, true)),
        ));
    }

    /**
     * Each property of a named schema at any depth, and each query field of an operation, whose name ends in `Ms`,
     * `Millis`, `Milliseconds` or `Minutes`, or holds `Hours` before another word, but those the standards keep.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function unitFindings(array $contract): array
    {
        $found = [];
        foreach ((array) ($contract['components']['schemas'] ?? []) as $name => $schema) {
            foreach (array_keys(self::properties((array) $schema, (string) $name)) as $where) {
                if (self::namesAnotherUnit(substr($where, (int) strrpos($where, '.') + 1))) {
                    $found[] = $where;
                }
            }
        }
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (! is_array($operation) || ! is_string($operation['operationId'] ?? null)) {
                    continue;
                }
                foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                    if (is_array($parameter) && ($parameter['in'] ?? null) === 'query' && is_string($parameter['name'] ?? null) && self::namesAnotherUnit($parameter['name'])) {
                        $found[] = "{$operation['operationId']} ?{$parameter['name']}";
                    }
                }
            }
        }

        return array_values(array_map(
            static fn (string $where): string => "{$where}: a field is named in a unit other than seconds",
            array_filter(array_unique($found), static fn (string $where): bool => ! in_array($where, self::UNIT_KEPT, true)),
        ));
    }

    /**
     * Whether a name ends in a unit smaller than a second or in minutes, or holds `Hours` before another word.
     */
    private static function namesAnotherUnit(string $name): bool
    {
        return preg_match('/(?:[a-z]Ms|Millis|Milliseconds|Minutes)$|[a-z]Hours[A-Z]/', $name) === 1;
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
