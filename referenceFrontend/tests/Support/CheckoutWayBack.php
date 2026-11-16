<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * The way back every start of a checkout carries (decision 23 of the phase 2 plan): the two fixed
 * addresses a payer sent away comes back to and the value that names the checkout, which the frontend
 * gives every plugin, whatever way it presents. For the tests of the pages that start a checkout.
 */
final class CheckoutWayBack
{
    /**
     * The body a start sent, less its way back, once the way back is held to its shape: an object of the
     * return address, ending in the frontend's fixed return path, the cancel address, ending in its fixed
     * cancel path, and a state of 16 to 200 letters, digits, dashes and underscores.
     *
     * @param  array<string, mixed>|string|null  $body  The body the start sent, as the fake API recorded it.
     * @return array<string, mixed>
     */
    public static function without(array|string|null $body): array
    {
        Assert::assertIsArray($body);
        $redirect = $body['redirect'] ?? null;
        Assert::assertIsArray($redirect, 'Every start of a checkout gives the way back.');
        Assert::assertSame(['returnAddress', 'cancelAddress', 'state'], array_keys($redirect));
        Assert::assertIsString($redirect['returnAddress']);
        Assert::assertIsString($redirect['cancelAddress']);
        Assert::assertIsString($redirect['state']);
        Assert::assertStringEndsWith('/checkout/return', $redirect['returnAddress']);
        Assert::assertStringEndsWith('/checkout/cancel', $redirect['cancelAddress']);
        Assert::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16,200}$/', $redirect['state']);
        unset($body['redirect']);

        return $body;
    }
}
