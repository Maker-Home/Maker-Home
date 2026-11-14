<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Contracts\RandomSource;

/**
 * A sign-in being finished (docs/design.md API-14, RFC 7636): the random secret that ties the one-time
 * code to the exchange that spends it. The frontend asks the server for the code with the secret's
 * fingerprint, the challenge, and exchanges the code at the token address with the secret itself, in
 * the same request, so the secret is never kept and never leaves the frontend's server but for the
 * token address.
 *
 * The secret is 32 random bytes in base64url, 43 characters, as RFC 7636 section 4.1 asks; the
 * challenge is the base64url of its SHA-256 (`S256`).
 */
final readonly class PendingSignIn
{
    /** How many random bytes the secret takes. */
    private const int RANDOM_BYTES = 32;

    /**
     * @param  string  $verifier  The random secret (PKCE's code verifier).
     */
    public function __construct(
        #[\SensitiveParameter] public string $verifier,
    ) {}

    /**
     * Start one, with a new secret.
     *
     * @param  RandomSource  $random  Where the secret comes from.
     */
    public static function start(RandomSource $random): self
    {
        return new self(self::base64Url($random->bytes(self::RANDOM_BYTES)));
    }

    /**
     * The secret's fingerprint, sent as the code's challenge, made with `S256`.
     */
    public function challenge(): string
    {
        return self::base64Url(hash('sha256', $this->verifier, true));
    }

    /**
     * Bytes as base64url with no padding (RFC 4648 section 5).
     *
     * @param  string  $bytes  The bytes.
     */
    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
