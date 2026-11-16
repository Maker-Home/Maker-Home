<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Support\SignIn\FrontendReturnAddresses;
use PHPUnit\Framework\TestCase;

/**
 * The addresses a frontend registers (docs/design.md API-14, R62; decision 23 of the plan): beside its
 * sign-in's, the reauthentication's and the checkout's two fixed paths on the same host and port, each once.
 */
final class FrontendReturnAddressesTest extends TestCase
{
    public function test_a_frontend_registers_its_reauthentication_and_its_two_checkout_addresses_on_its_own_host(): void
    {
        $this->assertSame([
            'https://frontend.example.org:8191/signIn/return',
            'https://frontend.example.org:8191/reauthentication/return',
            'https://frontend.example.org:8191/checkout/return',
            'https://frontend.example.org:8191/checkout/cancel',
            'https://other.example.org/signIn/return',
            'https://other.example.org/reauthentication/return',
            'https://other.example.org/checkout/return',
            'https://other.example.org/checkout/cancel',
        ], FrontendReturnAddresses::withReauthentications(['https://frontend.example.org:8191/signIn/return', 'https://other.example.org/signIn/return', 'https://other.example.org/checkout/return']));
    }

    public function test_an_address_that_is_not_absolute_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FrontendReturnAddresses::checkoutReturn('/signIn/return');
    }
}
