<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

/**
 * An address, or a range of addresses in CIDR form, as a block names it (docs/design.md SEC-7).
 *
 * A range is kept by its network: `203.0.113.77/24` is read as `203.0.113.0/24`. A single address is a
 * range of one, written without a prefix length. An IPv4 range never holds an IPv6 address, and the other
 * way round.
 */
final readonly class IpRange
{
    /**
     * @param  string  $network  The network's first address, as 4 or 16 bytes.
     * @param  int  $prefixLength  How many leading bits are fixed.
     */
    private function __construct(
        public string $network,
        public int $prefixLength,
    ) {}

    /**
     * Read an address or a range.
     *
     * @param  string  $text  `203.0.113.5`, `203.0.113.0/24`, `2001:db8::/32` and the like.
     * @return ?self Null when it is neither.
     */
    public static function parse(string $text): ?self
    {
        $parts = explode('/', $text);
        if (count($parts) > 2) {
            return null;
        }
        $address = IpAddress::parse($parts[0]);
        if ($address === null) {
            return null;
        }
        $bits = strlen($address->bytes) * 8;
        $prefixLength = $bits;
        if (count($parts) === 2) {
            // An IPv4 address written inside IPv6 takes an IPv6 prefix length, 96 longer than its own.
            $mapped = str_contains($parts[0], ':') && ! $address->isIpv6();
            if (preg_match('/^(0|[1-9][0-9]{0,2})$/', $parts[1]) !== 1) {
                return null;
            }
            $prefixLength = (int) $parts[1] - ($mapped ? 96 : 0);
            if ($prefixLength < 0 || $prefixLength > $bits) {
                return null;
            }
        }

        return new self(self::mask($address->bytes, $prefixLength), $prefixLength);
    }

    /**
     * Whether an address is in the range.
     *
     * @param  IpAddress  $address  The address.
     */
    public function contains(IpAddress $address): bool
    {
        return strlen($address->bytes) === strlen($this->network)
            && self::mask($address->bytes, $this->prefixLength) === $this->network;
    }

    /**
     * The canonical text: the address alone for a range of one, otherwise the network and its length.
     */
    public function text(): string
    {
        $address = (string) inet_ntop($this->network);

        return $this->prefixLength === strlen($this->network) * 8 ? $address : $address.'/'.$this->prefixLength;
    }

    /**
     * The bytes with every bit past the prefix cleared.
     *
     * @param  string  $bytes  The address's bytes.
     * @param  int  $prefixLength  How many leading bits to keep.
     */
    private static function mask(string $bytes, int $prefixLength): string
    {
        $masked = '';
        foreach (str_split($bytes) as $index => $byte) {
            $kept = max(0, min(8, $prefixLength - $index * 8));
            $masked .= chr(ord($byte) & (0xFF << (8 - $kept)) & 0xFF);
        }

        return $masked;
    }
}
