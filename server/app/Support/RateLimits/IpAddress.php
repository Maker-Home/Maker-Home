<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

/**
 * One network address, IPv4 or IPv6, in its canonical text (docs/design.md SEC-7, SEC-54).
 *
 * An IPv4 address written inside IPv6 (`::ffff:203.0.113.9`) is the IPv4 address, so one caller has one
 * text however its address arrived. IPv6 is written as PHP writes it, lower case and compressed.
 */
final readonly class IpAddress
{
    /** The prefix length an IPv6 caller is counted by: one home connection holds a whole /64. */
    public const int IPV6_COUNTED_PREFIX = 64;

    /** The first twelve bytes of an IPv4 address written inside IPv6. */
    private const string MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * @param  string  $bytes  The address as 4 or 16 bytes, already read.
     */
    private function __construct(public string $bytes) {}

    /**
     * Read an address.
     *
     * @param  string  $text  The address as sent, with no port and no prefix length.
     * @return ?self Null when it is not an address.
     */
    public static function parse(string $text): ?self
    {
        if ($text === '' || strlen($text) > 45 || filter_var($text, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bytes = inet_pton($text);
        if ($bytes === false) {
            return null;
        }
        if (strlen($bytes) === 16 && str_starts_with($bytes, self::MAPPED_PREFIX)) {
            $bytes = substr($bytes, 12);
        }

        return new self($bytes);
    }

    /**
     * Whether it is an IPv6 address.
     */
    public function isIpv6(): bool
    {
        return strlen($this->bytes) === 16;
    }

    /**
     * The canonical text.
     */
    public function text(): string
    {
        return (string) inet_ntop($this->bytes);
    }

    /**
     * What a limit by address counts it as: the address itself for IPv4, its /64 for IPv6.
     */
    public function countedAs(): string
    {
        if (! $this->isIpv6()) {
            return $this->text();
        }

        return (string) inet_ntop(substr($this->bytes, 0, 8).str_repeat("\0", 8)).'/'.self::IPV6_COUNTED_PREFIX;
    }
}
