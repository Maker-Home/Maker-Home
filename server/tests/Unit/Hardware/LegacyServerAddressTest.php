<?php

declare(strict_types=1);

namespace Tests\Unit\Hardware;

use App\Support\Hardware\HardwareSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The check of the setting `legacyHardwareServerAddress` (docs/design.md HW-4), the address a piece whose
 * key is sent is told to call: empty, or `http://`, a host and a port, at most 63 bytes, and nothing else.
 */
final class LegacyServerAddressTest extends TestCase
{
    /**
     * Addresses the check takes.
     *
     * @return array<string, array{0: string}>
     */
    public static function taken(): array
    {
        return [
            'empty' => [''],
            'a host and a port' => ['http://192.0.2.5:8193'],
            'a name and a slash' => ['http://members.example.org/'],
        ];
    }

    /**
     * Addresses the check refuses.
     *
     * @return array<string, array{0: string}>
     */
    public static function refused(): array
    {
        return [
            'https' => ['https://members.example.org'],
            'a path' => ['http://192.0.2.5:8193/api'],
            'a query' => ['http://192.0.2.5:8193/?a=1'],
            'a user' => ['http://user:pass@192.0.2.5'],
            'a space in the host' => ['http://a b'],
            'longer than 63' => ['http://'.str_repeat('a', 57).'.org'],
        ];
    }

    #[DataProvider('taken')]
    public function test_an_address_of_its_shape_is_taken(string $address): void
    {
        $this->assertNull((HardwareSettings::serverAddressCheck())($address));
    }

    #[DataProvider('refused')]
    public function test_any_other_address_is_refused(string $address): void
    {
        $this->assertIsString((HardwareSettings::serverAddressCheck())($address));
    }
}
