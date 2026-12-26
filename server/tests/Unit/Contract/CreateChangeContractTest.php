<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * A record's create and its change agree (API-1): each property the change of a record takes is one its create
 * takes, in its body or by its path, so a field a record is made with is the field it is changed by, and an act
 * that is no field, as retiring or moving, is an operation of its own.
 */
final class CreateChangeContractTest extends TestCase
{
    /** Where the contract names a schema of its own. */
    private const string SCHEMAS = '#/components/schemas/';

    /** Where the contract names a parameter of its own. */
    private const string PARAMETERS = '#/components/parameters/';

    /**
     * The properties a change takes that its create does not, each with its reason. A census that only shrinks.
     */
    public const array CHANGES_OF_THEIR_OWN = [
        'changeItem.pictureIds' => 'It orders the pictures, records of their own that are uploaded to an item that exists, so a create could send only an empty list.',
        'changeSession.range' => 'It is no field of a session: it gives one change to several sessions of a run (EVT-15).',
    ];

    public function test_a_change_takes_only_what_its_create_takes(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_change_that_takes_what_its_create_does_not(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['components']['schemas']['changeRoleRequest']['properties']['sketch'] = ['type' => 'boolean'];
        unset($contract['components']['schemas']['changeItemRequest']['properties']['pictureIds']);

        $this->assertSame([
            'changeRole: takes sketch, which createRole does not take',
            'CHANGES_OF_THEIR_OWN names changeItem.pictureIds, which the change does not take or its create takes',
        ], self::findings($contract), 'A change of a session takes programId, which its create takes by its path.');
    }

    /**
     * What is wrong with the changes of a contract: each property a `change<Record>` takes in its body is one
     * `create<Record>` takes, in its body or as a parameter of its path, but for {@see self::CHANGES_OF_THEIR_OWN},
     * each line of which must be such a property. A change with no create is passed by.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function findings(array $contract): array
    {
        $operations = self::operations($contract);
        $findings = [];
        $seen = [];
        foreach ($operations as $id => [$path, $operation]) {
            if (! str_starts_with($id, 'change') || ! isset($operations['create'.substr($id, 6)])) {
                continue;
            }
            $create = 'create'.substr($id, 6);
            [$createPath, $createOperation] = $operations[$create];
            $taken = [...self::bodyProperties($contract, $createOperation), ...self::pathParameters($contract, $createPath, $createOperation)];
            foreach (self::bodyProperties($contract, $operation) as $property) {
                if (in_array($property, $taken, true)) {
                    continue;
                }
                if (isset(self::CHANGES_OF_THEIR_OWN["{$id}.{$property}"])) {
                    $seen[] = "{$id}.{$property}";

                    continue;
                }
                $findings[] = "{$id}: takes {$property}, which {$create} does not take";
            }
        }
        foreach (array_keys(self::CHANGES_OF_THEIR_OWN) as $line) {
            if (! in_array($line, $seen, true)) {
                $findings[] = "CHANGES_OF_THEIR_OWN names {$line}, which the change does not take or its create takes";
            }
        }

        return $findings;
    }

    /**
     * Every operation of a contract by its id, with the path item it is of.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    private static function operations(array $contract): array
    {
        $operations = [];
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && is_string($operation['operationId'] ?? null)) {
                    $operations[$operation['operationId']] = [(array) $item, $operation];
                }
            }
        }

        return $operations;
    }

    /**
     * The properties an operation's JSON body takes at its first level; none for an operation with no body.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  array<string, mixed>  $operation  The operation as written.
     * @return list<string>
     */
    private static function bodyProperties(array $contract, array $operation): array
    {
        $schema = (array) ($operation['requestBody']['content']['application/json']['schema'] ?? []);
        $reference = $schema['$ref'] ?? null;
        if (is_string($reference) && str_starts_with($reference, self::SCHEMAS)) {
            $schema = (array) ($contract['components']['schemas'][substr($reference, strlen(self::SCHEMAS))] ?? []);
        }

        return array_map('strval', array_keys((array) ($schema['properties'] ?? [])));
    }

    /**
     * The names of the parameters an operation's path holds, written on the path or on the operation.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  array<string, mixed>  $item  The path item the operation is of.
     * @param  array<string, mixed>  $operation  The operation as written.
     * @return list<string>
     */
    private static function pathParameters(array $contract, array $item, array $operation): array
    {
        $names = [];
        foreach ([...(array) ($item['parameters'] ?? []), ...(array) ($operation['parameters'] ?? [])] as $parameter) {
            $parameter = (array) $parameter;
            $reference = $parameter['$ref'] ?? null;
            if (is_string($reference) && str_starts_with($reference, self::PARAMETERS)) {
                $parameter = (array) ($contract['components']['parameters'][substr($reference, strlen(self::PARAMETERS))] ?? []);
            }
            if (($parameter['in'] ?? null) === 'path' && is_string($parameter['name'] ?? null)) {
                $names[] = $parameter['name'];
            }
        }

        return $names;
    }
}
