<?php

declare(strict_types=1);

namespace App\Support\FirstParty;

/**
 * A frontend's address in canonical form (docs/design.md API-17, SEC-54): the scheme and the host in
 * lower case, and the port only where it is not the scheme's default. It is what a marked key states in
 * `MH-Frontend-Origin`, compared with the origins of the return addresses of the one client the key
 * names; where a link lands and the address a passkey is checked for.
 *
 * A stated address is one only where it is exactly an origin: a scheme of the web, a host, perhaps a
 * port, and nothing more, no path, no query, no name or password. A return address gives its origin
 * whatever path it has, but an address that names a user or a password has none, nor one with a space
 * about it or a host of other characters than a name's or a number address's. This is the one function
 * that makes an origin canonical: the passkeys' address reads it too.
 */
final readonly class FrontendOrigin
{
    /** The schemes a frontend is reached by, each with its default port. */
    private const array DEFAULT_PORTS = ['https' => 443, 'http' => 80];

    /** The shape of a host this compares: a name or a number address, as the sign-in pages allow one. */
    private const string HOST_PATTERN = '/^[a-z0-9.-]+$/';

    /**
     * @param  string  $scheme  The scheme, in lower case.
     * @param  string  $host  The host, in lower case.
     * @param  ?int  $port  The port; null where it is the scheme's default.
     */
    private function __construct(
        public string $scheme,
        public string $host,
        public ?int $port,
    ) {}

    /**
     * The origin a frontend stated, or null where what it stated is not exactly an origin.
     *
     * @param  string  $stated  The header's value.
     */
    public static function ofStated(string $stated): ?self
    {
        $parts = parse_url($stated);
        if (! is_array($parts) || array_diff(array_keys($parts), ['scheme', 'host', 'port']) !== []) {
            return null;
        }

        return self::of($parts);
    }

    /**
     * The origin of a return address, or null where it has none this compares.
     *
     * @param  string  $address  An absolute address.
     */
    public static function ofAddress(string $address): ?self
    {
        $parts = parse_url($address);

        return is_array($parts) ? self::of($parts) : null;
    }

    /**
     * Whether any of some return addresses has an origin this compares: a marked key for a client none
     * of whose addresses has one could never be matched by the first-party step.
     *
     * @param  list<string>  $addresses  The return addresses.
     */
    public static function anyIn(array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (self::ofAddress($address) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this is the origin of one of some return addresses.
     *
     * @param  list<string>  $addresses  The return addresses.
     */
    public function isOriginOfOneOf(array $addresses): bool
    {
        foreach ($addresses as $address) {
            $origin = self::ofAddress($address);
            if ($origin !== null && $origin->text() === $this->text()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The origin as text, `https://host[:port]`, which is also how the request attribute keeps it for a
     * part that reads it by name ({@see FirstPartyCall::ORIGIN_ATTRIBUTE}).
     */
    public function text(): string
    {
        return $this->scheme.'://'.$this->host.($this->port === null ? '' : ':'.$this->port);
    }

    /**
     * The origin of an address's parts.
     *
     * @param  array<string, int|string>  $parts  What parse_url() gave.
     */
    private static function of(array $parts): ?self
    {
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! array_key_exists($scheme, self::DEFAULT_PORTS) || preg_match(self::HOST_PATTERN, $host) !== 1) {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        return new self($scheme, $host, $port === self::DEFAULT_PORTS[$scheme] ? null : $port);
    }
}
