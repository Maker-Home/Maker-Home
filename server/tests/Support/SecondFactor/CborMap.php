<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

/**
 * A CBOR map in the order its pairs are written, keyed by text or integers, for
 * {@see SoftwareAuthenticator}.
 */
final readonly class CborMap
{
    /**
     * @param  list<array{0: int|string, 1: int|string|CborBytes|CborMap}>  $pairs  Each key and its value.
     */
    public function __construct(public array $pairs) {}
}
