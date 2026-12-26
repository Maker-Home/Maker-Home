<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\UndocumentedSchemas;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The generator stops at a property of the contract's schemas that says nothing of what it holds, in its
 * own words or its type's (API-9); the walk it stops by names each.
 */
#[Group('rules')]
final class ContractDescriptionsTest extends TestCase
{
    public function test_the_walk_names_a_property_with_no_words_and_lets_one_through_by_its_type_or_a_nested_row(): void
    {
        $schemas = [
            'tool' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string', 'description' => 'What it is called.'],
                'room' => ['$ref' => '#/components/schemas/room'],
                'steward' => ['oneOf' => [['$ref' => '#/components/schemas/room'], ['type' => 'null']]],
                'parts' => ['type' => 'array', 'description' => 'Its parts.', 'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]]],
                'note' => ['type' => 'string'],
            ]],
            'room' => ['type' => 'object', 'description' => 'A room of the shop.', 'properties' => ['floor' => ['type' => 'integer', 'description' => 'Its floor.']]],
        ];

        $this->assertSame([
            "tool.note: the property says nothing of what it holds, in its own description or its type's",
            "tool.parts.[].label: the property says nothing of what it holds, in its own description or its type's",
        ], UndocumentedSchemas::undescribed($schemas));
    }
}
