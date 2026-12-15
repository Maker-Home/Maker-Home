<?php

declare(strict_types=1);

namespace Tests\Unit\Areas;

use App\Services\Contract\ContractFiles;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The contract names no shop (docs/design.md D284): what was a shop is an area, so no path, operation,
 * tag, schema, property, parameter, permission or type of limit says shop, and the area's own shape names
 * the area it is inside and what it takes from above. The committed file is read, which other tests hold
 * to what the code generates.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ContractNamesNoShopTest extends TestCase
{
    public function test_no_name_in_the_contract_says_shop(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $names = [];
        foreach ($contract['paths'] as $path => $operations) {
            $names[] = (string) $path;
            foreach (is_array($operations) ? $operations : [] as $operation) {
                if (is_array($operation)) {
                    $names[] = (string) ($operation['operationId'] ?? '');
                    foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                        $names[] = is_array($parameter) ? (string) ($parameter['name'] ?? '') : '';
                    }
                }
            }
        }
        foreach ((array) ($contract['tags'] ?? []) as $tag) {
            $names[] = is_array($tag) ? (string) ($tag['name'] ?? '') : '';
        }
        foreach ($contract['components']['schemas'] as $schema => $shape) {
            $names[] = (string) $schema;
            array_push($names, ...array_map(strval(...), array_keys((array) (is_array($shape) ? ($shape['properties'] ?? []) : []))));
        }
        array_push($names, ...array_map(strval(...), array_keys((array) ($contract['x-catalogues']['permissions'] ?? []))));
        $limits = [];
        foreach ((array) ($contract['x-catalogues']['permissions'] ?? []) as $permission) {
            array_push($limits, ...(array) (is_array($permission) ? ($permission['mayBeLimitedTo'] ?? []) : []));
        }

        $this->assertSame([], array_values(array_filter($names, static fn (string $name): bool => stripos($name, 'shop') !== false)));
        $this->assertSame(['area'], array_values(array_unique(array_filter($limits, static fn (mixed $type): bool => $type !== 'mailingList' && $type !== 'program'))));
        $area = (array) ($contract['components']['schemas']['accessArea']['properties'] ?? []);
        foreach (['parent', 'address', 'addressInheritedFrom', 'outOfServiceInheritedFrom'] as $field) {
            $this->assertArrayHasKey($field, $area);
        }
        $this->assertArrayNotHasKey('outsideDoor', $area);
    }
}
