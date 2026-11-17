<?php

declare(strict_types=1);

namespace Tests\Support\Badges;

use App\Support\Badges\BadgeCode;

/**
 * A phone's badge key for tests (docs/design.md ACC-5): an Ed25519 key pair made with sodium, as a
 * phone's browser makes one, and the codes it signs, of the full production shape.
 */
final readonly class PhoneKey
{
    /**
     * @param  non-empty-string  $secretKey  The key pair's secret key, 64 bytes.
     */
    private function __construct(#[\SensitiveParameter] private string $secretKey) {}

    /**
     * A new key pair.
     */
    public static function make(): self
    {
        return new self(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
    }

    /**
     * The public key as it is enrolled: 32 bytes in base64url with no padding.
     */
    public function publicKey(): string
    {
        return BadgeCode::encode(sodium_crypto_sign_publickey_from_secretkey($this->secretKey));
    }

    /**
     * A code this key signs, as the phone shows it.
     *
     * @param  string  $personId  The person's public id it names.
     * @param  string  $enrollmentId  The enrollment's public id it names.
     * @param  int  $issuedAt  The phone's clock, in seconds since the epoch.
     */
    public function code(string $personId, string $enrollmentId, int $issuedAt): string
    {
        $payload = BadgeCode::payloadOf($personId, $enrollmentId, $issuedAt);

        return BadgeCode::textOf($payload, sodium_crypto_sign_detached($payload, $this->secretKey));
    }
}
