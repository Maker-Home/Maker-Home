<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Contracts\RandomSource;

/**
 * A sign-in that has been started and not finished (docs/design.md API-14, step 1, RFC 7636): the
 * random secret, the state that ties the answer to this request, and the frontend's page to go back to
 * afterwards. All three stay in the session store; the browser is given only the state and the
 * secret's fingerprint, the challenge.
 *
 * The secret is 32 random bytes in base64url, 43 characters, as RFC 7636 section 4.1 asks; the
 * challenge is the base64url of its SHA-256 (`S256`).
 */
final readonly class PendingSignIn
{
    /** How many random bytes the secret and the state each take. */
    private const int RANDOM_BYTES = 32;

    /**
     * @param  string  $verifier  The random secret (PKCE's code verifier).
     * @param  string  $state  The random value sent and expected back.
     * @param  string  $returnTo  The path on the frontend to go to once signed in.
     */
    public function __construct(
        public string $verifier,
        public string $state,
        public string $returnTo,
    ) {}

    /**
     * Start one, with a new secret and state.
     *
     * @param  RandomSource  $random  Where the secret and the state come from.
     * @param  string  $returnTo  The path on the frontend to go to once signed in.
     */
    public static function start(RandomSource $random, string $returnTo): self
    {
        return new self(
            self::base64Url($random->bytes(self::RANDOM_BYTES)),
            self::base64Url($random->bytes(self::RANDOM_BYTES)),
            $returnTo,
        );
    }

    /**
     * Read one back from the session store.
     *
     * @param  array<array-key, mixed>  $stored  The array the store held, as {@see toArray()} wrote it
     *                                           (`verifier`, `state` and `returnTo`, each a string) or of
     *                                           another shape.
     * @return ?self Null when it is not one.
     */
    public static function fromStored(array $stored): ?self
    {
        if (! is_string($stored['verifier'] ?? null) || ! is_string($stored['state'] ?? null)
            || ! is_string($stored['returnTo'] ?? null)) {
            return null;
        }

        return new self($stored['verifier'], $stored['state'], $stored['returnTo']);
    }

    /**
     * The fields as the session store keeps them.
     *
     * @return array{verifier: string, state: string, returnTo: string}
     */
    public function toArray(): array
    {
        return ['verifier' => $this->verifier, 'state' => $this->state, 'returnTo' => $this->returnTo];
    }

    /**
     * The secret's fingerprint, sent as `code_challenge` with the method `S256`.
     */
    public function challenge(): string
    {
        return self::base64Url(hash('sha256', $this->verifier, true));
    }

    /**
     * Whether the state that came back is this sign-in's, compared in constant time.
     *
     * @param  string  $returned  The state the browser came back with.
     */
    public function matches(string $returned): bool
    {
        return hash_equals($this->state, $returned);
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
