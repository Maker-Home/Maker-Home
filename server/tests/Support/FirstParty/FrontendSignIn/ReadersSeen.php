<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

/**
 * What the parts that read the first-party step's request attributes found on a call, for a test to read
 * back.
 */
final readonly class ReadersSeen
{
    /**
     * @param  string  $passkeyOrigin  The address a passkey is checked for.
     * @param  string  $device  The device a sign-in is shown as.
     */
    public function __construct(
        public string $passkeyOrigin,
        public string $device,
    ) {}
}
