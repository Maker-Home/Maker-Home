<?php

declare(strict_types=1);

namespace Tests\Unit\AppData;

use App\Services\Contract\ContractFiles;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * What an app keeps is answered by its own two operations, and given beside the read of who is calling by its
 * include alone (docs/design.md API-27): no other operation's answer and no other schema but that read's map of
 * includes carries the schema `appData`, so no other read of a person, list or include can grow to give it. The committed file is read, which other tests hold to what the code
 * generates.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class AppDataAnsweredAloneTest extends TestCase
{
    /** The reference to the schema. */
    private const string REFERENCE = '#/components/schemas/appData';

    public function test_only_the_read_and_the_change_of_app_data_answer_its_schema_and_only_the_include_of_who_is_calling_holds_it(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $operations = [];
        foreach ($contract['paths'] as $operationsOfPath) {
            foreach (is_array($operationsOfPath) ? $operationsOfPath : [] as $operation) {
                if (is_array($operation) && self::refersTo($operation)) {
                    $operations[] = (string) ($operation['operationId'] ?? '');
                }
            }
        }
        $schemas = [];
        foreach ($contract['components']['schemas'] as $name => $schema) {
            if (self::refersTo($schema)) {
                $schemas[] = (string) $name;
            }
        }

        $this->assertEqualsCanonicalizing(['readAppData', 'changeAppData'], $operations);
        $this->assertSame(['currentTokenIncluded'], $schemas, 'No other schema holds it.');
    }

    /**
     * Whether a part of the contract refers to the schema anywhere inside it.
     *
     * @param  scalar|array<array-key, mixed>|null  $part  The part, as the contract's JSON decodes it.
     */
    private static function refersTo(mixed $part): bool
    {
        if (! is_array($part)) {
            return false;
        }
        if (($part['$ref'] ?? null) === self::REFERENCE) {
            return true;
        }
        foreach ($part as $inside) {
            if (self::refersTo($inside)) {
                return true;
            }
        }

        return false;
    }
}
