<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * The two halves of the key pair that signs people's tokens (docs/design.md API-15), in PEM. The
 * private half is a secret: it is never logged, put in an audit entry or answered.
 */
final readonly class SigningKeyPair
{
    /**
     * @param  string  $privateKey  The private half, which signs.
     * @param  string  $publicKey  The public half, which checks.
     */
    public function __construct(
        #[\SensitiveParameter] public string $privateKey,
        public string $publicKey,
    ) {}

    /**
     * Nothing of the private half, should the pair ever be dumped.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['publicKey' => $this->publicKey];
    }
}
