<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Hardware;

use App\ApiClient\HardwareType;
use PHPUnit\Framework\TestCase;

/**
 * The preset Set up sends is the client's (docs/design.md HW-4): each type of hardware's `preset()` is
 * its row's preset in the contract's catalogue of hardware types, so no call reads the contract.
 */
final class HardwarePresetsTest extends TestCase
{
    public function test_each_types_preset_is_its_rows_preset_in_the_contract(): void
    {
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $rows = $contract['x-catalogues']['hardwareTypes'];

        $this->assertSame(array_keys($rows), array_map(static fn (HardwareType $type): string => $type->value, HardwareType::cases()));
        foreach (HardwareType::cases() as $type) {
            $this->assertSame($rows[$type->value]['preset'], $type->preset(), $type->value);
        }
    }
}
