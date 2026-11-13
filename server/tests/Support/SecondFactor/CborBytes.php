<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

/**
 * A CBOR byte string, told apart from a text string, for {@see SoftwareAuthenticator}.
 */
final readonly class CborBytes
{
    /**
     * @param  string  $bytes  The raw bytes.
     */
    public function __construct(public string $bytes) {}
}
