<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Every property of the contract's schemas says what it holds, in its own words or its type's (API-9).
 */
#[Group('rules')]
final class ContractDescriptionsTest extends TestCase
{
    public function test_every_property_of_the_contract_says_what_it_holds(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame)));

        $this->assertSame([], self::undescribed($contract));
    }

    public function test_the_walk_names_a_property_with_no_words_and_lets_one_through_by_its_type_or_a_nested_row(): void
    {
        $contract = ['components' => ['schemas' => [
            'tool' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string', 'description' => 'What it is called.'],
                'room' => ['$ref' => '#/components/schemas/room'],
                'steward' => ['oneOf' => [['$ref' => '#/components/schemas/room'], ['type' => 'null']]],
                'parts' => ['type' => 'array', 'description' => 'Its parts.', 'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]]],
                'note' => ['type' => 'string'],
            ]],
            'room' => ['type' => 'object', 'description' => 'A room of the shop.', 'properties' => ['floor' => ['type' => 'integer', 'description' => 'Its floor.']]],
        ]]];

        $this->assertSame(['tool.note', 'tool.parts.[].label'], self::undescribed($contract));
    }

    /**
     * Each property of the contract's schemas, at any depth of an object or a list's rows written in
     * place, whose schema has no description and refers to no schema that has one.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @return list<string> `schema.path.field`, `[]` for a list's rows.
     */
    public static function undescribed(array $contract): array
    {
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = $contract['components']['schemas'] ?? [];
        $lines = [];
        foreach ($schemas as $name => $schema) {
            $lines = [...$lines, ...self::walk($schema, (string) $name, $schemas)];
        }
        sort($lines);

        return $lines;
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
        $lines = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $field => $property) {
            if (! is_array($property)) {
                continue;
            }
            if (! self::described($property, $schemas)) {
                $lines[] = "{$path}.{$field}";
            }
            if (isset($property['properties'])) {
                $lines = [...$lines, ...self::walk($property, "{$path}.{$field}", $schemas)];
            }
            if (is_array($property['items'] ?? null) && isset($property['items']['properties'])) {
                $lines = [...$lines, ...self::walk($property['items'], "{$path}.{$field}.[]", $schemas)];
            }
        }

        return $lines;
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
        $reference = $property['$ref'] ?? null;
        if (is_string($reference)) {
            return ($schemas[substr($reference, strlen('#/components/schemas/'))]['description'] ?? '') !== '';
        }
        foreach (is_array($property['oneOf'] ?? null) ? $property['oneOf'] : [] as $one) {
            if (is_array($one) && ($one['type'] ?? null) !== 'null' && self::described($one, $schemas)) {
                return true;
            }
        }

        return false;
    }
}
