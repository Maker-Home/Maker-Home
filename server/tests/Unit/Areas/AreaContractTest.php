<?php

declare(strict_types=1);

namespace Tests\Unit\Areas;

use App\Services\Contract\ContractFiles;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/** The committed contract limits a permission by area, and an area carries its place in the tree (ACC-29). */
#[Group('rules')]
final class AreaContractTest extends TestCase
{
    public function test_a_permission_is_limited_by_area_and_an_area_carries_its_parent_address_and_what_it_inherits(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $limits = [];
        foreach ((array) ($contract['x-catalogues']['permissions'] ?? []) as $permission) {
            array_push($limits, ...(array) (is_array($permission) ? ($permission['mayBeLimitedTo'] ?? []) : []));
        }

        $this->assertSame(['area'], array_values(array_unique(array_filter($limits, static fn (mixed $type): bool => $type !== 'mailingList' && $type !== 'program'))));
        $area = (array) ($contract['components']['schemas']['accessArea']['properties'] ?? []);
        foreach (['parent', 'address', 'addressInheritedFrom', 'outOfServiceInheritedFrom'] as $field) {
            $this->assertArrayHasKey($field, $area);
        }
    }
}
