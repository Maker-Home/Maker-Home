<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Enums\Catalogue\RefusalCode;
use App\Services\Integrations\SettingAddressCheck;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The check of an address a provider's setting is given (docs/design.md SEC-65): an https address of a
 * host outside this network passes, and anything else is refused.
 */
final class SettingAddressCheckTest extends TestCase
{
    /**
     * Addresses and whether each passes.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function addresses(): array
    {
        return [
            'https outside' => ['https://api.example.com/v1/send', true],
            'a public address' => ['https://203.0.113.9/', true],
            'plain http' => ['http://api.example.com/', false],
            'loopback' => ['https://127.0.0.1/', false],
            'private' => ['https://192.0.2.1/', false],
            'IPv6 loopback' => ['https://[::1]/', false],
            'credentials' => ['https://user:pass@api.example.com/', false],
            'localhost' => ['https://localhost/', false],
            'a local name' => ['https://printer.local/', false],
            'not an address' => ['api.example.com', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_only_an_https_address_of_a_host_outside_this_network_passes(string $address, bool $passes): void
    {
        $answer = (new SettingAddressCheck)->check($address, 'endpoint');

        if ($passes) {
            $this->assertTrue($answer);

            return;
        }
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::AddressRefused, $answer->code);
    }
}
