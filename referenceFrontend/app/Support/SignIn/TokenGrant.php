<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * A signed-in person's token and its renewal value, as the token address gave them (docs/design.md
 * API-14, API-15). Kept in the frontend's session store and never given to the browser (API-16).
 *
 * It is due for renewal from half its life, so a renewal the server's limit holds back, or that cannot
 * be made for a while, has minutes to pass before the token ends, and a call made with it does not
 * arrive after it has.
 */
final readonly class TokenGrant
{
    /** How long before its end a token is renewed when its life is not known, in seconds. */
    public const int RENEW_BEFORE = 30;

    /** When it is due for renewal, in seconds since the Unix epoch. */
    public int $renewAt;

    /**
     * @param  string  $accessToken  The person's token, sent as `Authorization: Bearer`.
     * @param  string  $refreshToken  The renewal value, replaced at each renewal.
     * @param  int  $expiresAt  When the token ends, in seconds since the Unix epoch.
     * @param  ?int  $renewAt  When it is due for renewal, in seconds since the Unix epoch; null when its
     *                         life is not known (one kept before the moment was), which is
     *                         {@see RENEW_BEFORE} before its end.
     */
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public int $expiresAt,
        ?int $renewAt = null,
    ) {
        $this->renewAt = $renewAt ?? $expiresAt - self::RENEW_BEFORE;
    }

    /**
     * Read the token address's answer.
     *
     * @param  array<array-key, mixed>  $answer  The decoded JSON of the answer.
     * @param  int  $now  The moment the answer came, in seconds since the Unix epoch.
     * @return ?self Null when the answer is not a bearer token with a renewal value and a lifetime.
     */
    public static function fromAnswer(array $answer, int $now): ?self
    {
        $type = $answer['token_type'] ?? null;
        $accessToken = $answer['access_token'] ?? null;
        $refreshToken = $answer['refresh_token'] ?? null;
        $expiresIn = $answer['expires_in'] ?? null;
        if (! is_string($type) || strcasecmp($type, 'Bearer') !== 0 || ! is_string($accessToken) || $accessToken === ''
            || ! is_string($refreshToken) || $refreshToken === '' || ! is_int($expiresIn) || $expiresIn < 1) {
            return null;
        }

        return new self($accessToken, $refreshToken, $now + $expiresIn, $now + intdiv($expiresIn, 2));
    }

    /**
     * Read one back from the session store.
     *
     * @param  array<array-key, mixed>  $stored  The array the store held, as {@see toArray()} wrote it
     *                                           (`accessToken` and `refreshToken` strings, `expiresAt` and
     *                                           `renewAt` ints, `renewAt` missing from one kept before it
     *                                           was) or of another shape.
     * @return ?self Null when it is not one.
     */
    public static function fromStored(array $stored): ?self
    {
        if (! is_string($stored['accessToken'] ?? null) || ! is_string($stored['refreshToken'] ?? null)
            || ! is_int($stored['expiresAt'] ?? null)) {
            return null;
        }

        $renewAt = $stored['renewAt'] ?? null;

        return new self($stored['accessToken'], $stored['refreshToken'], $stored['expiresAt'], is_int($renewAt) ? $renewAt : null);
    }

    /**
     * The fields as the session store keeps them.
     *
     * @return array{accessToken: string, refreshToken: string, expiresAt: int, renewAt: int}
     */
    public function toArray(): array
    {
        return ['accessToken' => $this->accessToken, 'refreshToken' => $this->refreshToken, 'expiresAt' => $this->expiresAt, 'renewAt' => $this->renewAt];
    }

    /**
     * Whether the token can still be sent: it has not ended.
     *
     * @param  int  $now  The moment, in seconds since the Unix epoch.
     */
    public function isUsable(int $now): bool
    {
        return $now < $this->expiresAt;
    }

    /**
     * Whether the token should be renewed before it is used.
     *
     * @param  int  $now  The moment, in seconds since the Unix epoch.
     */
    public function isDueForRenewal(int $now): bool
    {
        return $now >= $this->renewAt;
    }
}
