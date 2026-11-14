<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * The addresses a frontend registers as a client (docs/design.md API-14, SEC-59): the one its sign-in
 * comes back to, and, on the same host, the one its fresh proof comes back to, which the server checks
 * exactly as it checks the first. A frontend registered with only the first cannot ask for a fresh
 * proof, so every change that needs one is refused. The sample data's frontend and a frontend registered
 * from the command line are given both by this one rule.
 */
final class FrontendReturnAddresses
{
    /** The path on a frontend a fresh proof comes back to, on the host its sign-in comes back to. */
    public const string FRESH_PROOF_PATH = '/freshProof/return';

    /**
     * The address a frontend's fresh proof comes back to: the fresh proof's path on the host of its
     * sign-in's return address.
     *
     * @param  string  $returnAddress  The address its sign-in comes back to.
     *
     * @throws \InvalidArgumentException When it is not an absolute address.
     */
    public static function freshProof(string $returnAddress): string
    {
        $scheme = parse_url($returnAddress, PHP_URL_SCHEME);
        $host = parse_url($returnAddress, PHP_URL_HOST);
        $port = parse_url($returnAddress, PHP_URL_PORT);
        if (! is_string($scheme) || ! is_string($host)) {
            throw new \InvalidArgumentException('A frontend\'s return address is an absolute address.');
        }

        return $scheme.'://'.$host.(is_int($port) ? ':'.$port : '').self::FRESH_PROOF_PATH;
    }

    /**
     * The addresses given, each followed by its host's fresh proof address where that is not given
     * already, every address once, in order.
     *
     * @param  list<string>  $returnAddresses  The absolute addresses given.
     * @return list<string>
     *
     * @throws \InvalidArgumentException When one is not an absolute address.
     */
    public static function withFreshProofs(array $returnAddresses): array
    {
        $all = [];
        foreach ($returnAddresses as $address) {
            $all[] = $address;
            $all[] = self::freshProof($address);
        }

        return array_values(array_unique($all));
    }
}
