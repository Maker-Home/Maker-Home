<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\CarbonClock;
use App\Support\FrontendWiring;
use App\Support\SystemRandomSource;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The frontend's wiring answers each value without a trailing slash on an address, a missing value stops the first use
 * naming the variable, the clock is Carbon's in UTC so a test can move it, and the system random source gives the bytes
 * asked for.
 */
final class SupportTest extends TestCase
{
    public function test_the_wiring_answers_each_value_without_a_trailing_slash_on_an_address(): void
    {
        $wiring = FrontendWiring::fromConfiguration([
            'api_url' => 'https://api.example/',
            'frontend_key' => 'mhk_front_secret',
            'client_id' => 'client',
            'client_secret' => 'clientSecret',
            'source_url' => 'https://source.example/code',
            'front_address_header' => 'X-Front',
            'front_scheme_header' => 'X-Front-Scheme',
        ]);

        $this->assertSame('https://api.example', $wiring->apiUrl());
        $this->assertSame('mhk_front_secret', $wiring->frontendKey());
        $this->assertSame('client', $wiring->clientId());
        $this->assertSame('clientSecret', $wiring->clientSecret());
        $this->assertSame('https://source.example/code', $wiring->sourceUrl());
        $this->assertSame('X-Front', $wiring->frontAddressHeader);
        $this->assertSame('X-Front-Scheme', $wiring->frontSchemeHeader());
    }

    public function test_a_missing_value_stops_the_first_use_naming_the_variable(): void
    {
        $wiring = FrontendWiring::fromConfiguration(['api_url' => 42]);

        $this->assertSame('', $wiring->frontAddressHeader);
        $this->assertSame('X-Forwarded-Proto', $wiring->frontSchemeHeader(), 'With no header named, the usual one: a request on the connector is never taken for HTTPS on nothing.');
        foreach ([
            'MH_API_URL' => $wiring->apiUrl(...),
            'MH_FRONTEND_KEY' => $wiring->frontendKey(...),
            'MH_CLIENT_ID' => $wiring->clientId(...),
            'MH_CLIENT_SECRET' => $wiring->clientSecret(...),
            'MH_SOURCE_URL' => $wiring->sourceUrl(...),
        ] as $variableName => $read) {
            try {
                $read();
                $this->fail("{$variableName} was not asked for.");
            } catch (\RuntimeException $failure) {
                $this->assertStringContainsString($variableName, $failure->getMessage());
            }
        }
    }

    public function test_the_clock_is_carbons_in_utc_so_a_test_can_move_it(): void
    {
        $moment = CarbonImmutable::now('UTC')->addDays(3)->startOfSecond();
        CarbonImmutable::setTestNow($moment);
        try {
            $now = (new CarbonClock)->now();
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertTrue($moment->equalTo($now));
        $this->assertSame('UTC', $now->getTimezone()->getName());
    }

    public function test_the_system_random_source_gives_the_bytes_asked_for_and_refuses_none(): void
    {
        $random = new SystemRandomSource;

        $this->assertSame(32, strlen($random->bytes(32)));
        $this->assertNotSame($random->bytes(16), $random->bytes(16));
        $this->expectException(\ValueError::class);
        $random->bytes(0);
    }
}
