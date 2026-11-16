<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * The addresses a frontend registers as a client (docs/design.md API-14, SEC-59, R62; decision 23 of the
 * plan): the one its sign-in comes back to, and, on the same host, the one its reauthentication comes back to
 * and the two a checkout that sends the payer away brings them back to, which the server checks exactly
 * as it checks the first. A frontend registered with only the first cannot ask for a reauthentication, so
 * every change that needs one is refused, and cannot send a payer to a payment company's own page. The
 * sample data's frontend and a frontend registered from the command line are given all of them by this
 * one rule.
 */
final class FrontendReturnAddresses
{
    /** The path on a frontend a reauthentication comes back to, on the host its sign-in comes back to. */
    public const string REAUTHENTICATION_PATH = '/reauthentication/return';

    /** The path on a frontend a payer comes back to from a payment company's page after going through with it. */
    public const string CHECKOUT_RETURN_PATH = '/checkout/return';

    /** The path on a frontend a payer comes back to from a payment company's page after turning back. */
    public const string CHECKOUT_CANCEL_PATH = '/checkout/cancel';

    /**
     * The address a frontend's reauthentication comes back to: the reauthentication's path on the host of its
     * sign-in's return address.
     *
     * @param  string  $returnAddress  The address its sign-in comes back to.
     *
     * @throws \InvalidArgumentException When it is not an absolute address.
     */
    public static function reauthentication(string $returnAddress): string
    {
        return self::onHostOf($returnAddress, self::REAUTHENTICATION_PATH);
    }

    /**
     * The address a frontend's payer comes back to from a payment company's page after going through with
     * it: the checkout's return path on the host of its sign-in's return address.
     *
     * @param  string  $returnAddress  The address its sign-in comes back to.
     *
     * @throws \InvalidArgumentException When it is not an absolute address.
     */
    public static function checkoutReturn(string $returnAddress): string
    {
        return self::onHostOf($returnAddress, self::CHECKOUT_RETURN_PATH);
    }

    /**
     * The address a frontend's payer comes back to from a payment company's page after turning back.
     *
     * @param  string  $returnAddress  The address its sign-in comes back to.
     *
     * @throws \InvalidArgumentException When it is not an absolute address.
     */
    public static function checkoutCancel(string $returnAddress): string
    {
        return self::onHostOf($returnAddress, self::CHECKOUT_CANCEL_PATH);
    }

    /**
     * The addresses given, each followed by its host's reauthentication address and its two checkout addresses
     * where they are not given already, every address once, in order.
     *
     * @param  list<string>  $returnAddresses  The absolute addresses given.
     * @return list<string>
     *
     * @throws \InvalidArgumentException When one is not an absolute address.
     */
    public static function withReauthentications(array $returnAddresses): array
    {
        $all = [];
        foreach ($returnAddresses as $address) {
            $all[] = $address;
            $all[] = self::reauthentication($address);
            $all[] = self::checkoutReturn($address);
            $all[] = self::checkoutCancel($address);
        }

        return array_values(array_unique($all));
    }

    /**
     * A fixed path on the host of an address: its scheme, host and port, and the path.
     *
     * @param  string  $address  The address.
     * @param  string  $path  The path, from its first slash.
     *
     * @throws \InvalidArgumentException When it is not an absolute address.
     */
    private static function onHostOf(string $address, string $path): string
    {
        $scheme = parse_url($address, PHP_URL_SCHEME);
        $host = parse_url($address, PHP_URL_HOST);
        $port = parse_url($address, PHP_URL_PORT);
        if (! is_string($scheme) || ! is_string($host)) {
            throw new \InvalidArgumentException('A frontend\'s return address is an absolute address.');
        }

        return $scheme.'://'.$host.(is_int($port) ? ':'.$port : '').$path;
    }
}
