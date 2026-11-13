<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * One network address, IPv4 or IPv6, in its canonical text (docs/design.md SEC-54).
 *
 * An IPv4 address written inside IPv6 (`::ffff:203.0.113.9`) is the IPv4 address, so one person has one
 * text however their address arrived. IPv6 is written as PHP writes it, lower case and compressed. A
 * port, a prefix length or a list is not an address.
 */
final readonly class IpAddress
{
    /** The first twelve bytes of an IPv4 address written inside IPv6. */
    private const string MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** The longest text an address can have. */
    private const int LONGEST = 45;

    /**
     * @param  string  $bytes  The address as 4 or 16 bytes.
     */
    private function __construct(private string $bytes) {}

    /**
     * Read an address.
     *
     * @param  string  $text  The address as sent.
     * @return ?self Null when it is not an address.
     */
    public static function parse(string $text): ?self
    {
        if ($text === '' || strlen($text) > self::LONGEST || filter_var($text, FILTER_VALIDATE_IP) === false) {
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
     * The canonical text.
     */
    public function text(): string
    {
        return (string) inet_ntop($this->bytes);
    }
}
