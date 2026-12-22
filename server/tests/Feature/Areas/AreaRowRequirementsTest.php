<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

/**
 * Each row of the list of areas carries what a person must have to be in it (docs/design.md ACC-30, R581): its own
 * requirements and those of each area above it, as the area's read gives them, so a page of areas reads none of
 * them alone.
 */
final class AreaRowRequirementsTest extends AreasTestCase
{
    public function test_each_row_carries_the_requirements_its_read_gives(): void
    {
        $admin = $this->manager();
        [$building, $own] = $this->chain($admin['headers'], 2);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$building.'/requirements', ['certifications' => [], 'requirements' => [['type' => 'identityCheck']]], $admin['headers'])->assertStatus(200);

        $rows = array_column((array) $this->callOperation('GET', '/api/v1/areas?limit=200', headers: $admin['headers'])->assertStatus(200)->json('items'), 'requirements', 'id');

        foreach ([$building, $own] as $id) {
            $read = $this->callOperation('GET', '/api/v1/areas/'.$id, headers: $admin['headers'])->assertStatus(200);
            $this->assertSame($read->json('requirements'), $rows[$id] ?? null, 'The row carries what the read gives.');
        }
        $this->assertSame([['type' => 'identityCheck', 'document' => null, 'from' => null]], self::withoutTags($rows[$building]));
        $this->assertSame($building, $rows[$own][0]['from']['id'] ?? null, 'The area inside carries what the area above it requires.');
    }
}
