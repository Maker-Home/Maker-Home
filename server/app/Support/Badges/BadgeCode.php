<?php

declare(strict_types=1);

namespace App\Support\Badges;

use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The text of a badge's code, as a phone makes it and a reader sends it (docs/design.md ACC-5, SEC-10):
 * `mb.v1.<payload>.<signature>`, each part in base64url with no padding. The payload is
 * `personId|enrollmentId|issuedAt`: the person's and the enrollment's public ids and the phone's clock in
 * whole seconds; the signature is the Ed25519 signature of the payload's bytes by the enrollment's key,
 * 64 bytes. A whole code is 168 characters.
 *
 * It reads a text and says nothing of whether it is signed: that is checked against the enrollment's key.
 * A code is accepted from {@see OLDEST_SECONDS} before the server's clock to {@see AHEAD_SECONDS} after it.
 * It holds a scanned credential, a secret: it is never logged, kept or put in a message.
 */
final readonly class BadgeCode
{
    /** What every code of this version begins with. */
    public const string PREFIX = 'mb.v1.';

    /** How old a code may be when it is checked, in seconds: a phone shows each for 8. */
    public const int OLDEST_SECONDS = 15;

    /** How far ahead of the server's clock a code may say it was made, in seconds. */
    public const int AHEAD_SECONDS = 5;

    /** The length of a signature, in bytes. */
    public const int SIGNATURE_BYTES = SODIUM_CRYPTO_SIGN_BYTES;

    /** The longest a code is read: anything longer is not one. */
    private const int LONGEST = 256;

    /**
     * @param  string  $personId  The person's public id the code names.
     * @param  string  $enrollmentId  The enrollment's public id the code names.
     * @param  int  $issuedAt  When the phone says it made the code, in seconds since the epoch.
     * @param  string  $payload  The payload's bytes, as signed.
     * @param  string  $signature  The signature's bytes, 64 of them.
     */
    private function __construct(
        public string $personId,
        public string $enrollmentId,
        public int $issuedAt,
        #[\SensitiveParameter] public string $payload,
        #[\SensitiveParameter] public string $signature,
    ) {}

    /**
     * Read a text as a code.
     *
     * @param  string  $text  The text as it was scanned.
     * @return ?self Null for a text that is not shaped as a code of this version.
     */
    public static function parse(#[\SensitiveParameter] string $text): ?self
    {
        if (strlen($text) > self::LONGEST || ! str_starts_with($text, self::PREFIX)) {
            return null;
        }
        $parts = explode('.', substr($text, strlen(self::PREFIX)));
        if (count($parts) !== 2) {
            return null;
        }
        $payload = self::decode($parts[0]);
        $signature = self::decode($parts[1]);
        if ($payload === null || $signature === null || strlen($signature) !== self::SIGNATURE_BYTES) {
            return null;
        }
        $fields = explode('|', $payload);
        if (count($fields) !== 3 || preg_match('/^[1-9][0-9]{0,11}$/', $fields[2]) !== 1) {
            return null;
        }
        foreach ([$fields[0], $fields[1]] as $id) {
            if (PublicId::fromText($id) instanceof Refusal) {
                return null;
            }
        }

        return new self($fields[0], $fields[1], (int) $fields[2], $payload, $signature);
    }

    /**
     * The payload a phone signs.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $enrollmentId  The enrollment's public id.
     * @param  int  $issuedAt  The phone's clock, in seconds since the epoch.
     */
    public static function payloadOf(string $personId, string $enrollmentId, int $issuedAt): string
    {
        return $personId.'|'.$enrollmentId.'|'.$issuedAt;
    }

    /**
     * The text of a code, from its payload and its signature.
     *
     * @param  string  $payload  The payload's bytes.
     * @param  string  $signature  The signature's bytes.
     */
    public static function textOf(string $payload, #[\SensitiveParameter] string $signature): string
    {
        return self::PREFIX.self::encode($payload).'.'.self::encode($signature);
    }

    /**
     * Bytes in base64url with no padding.
     *
     * @param  string  $bytes  The bytes.
     */
    public static function encode(#[\SensitiveParameter] string $bytes): string
    {
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * The bytes of a text in base64url with no padding, read strictly.
     *
     * @param  string  $text  The text.
     * @return ?string Null for a text that is not base64url with no padding, or is empty.
     */
    public static function decode(#[\SensitiveParameter] string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }
        try {
            $bytes = sodium_base642bin($text, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }

        return self::encode($bytes) === $text ? $bytes : null;
    }

    /**
     * Whether the code's moment is inside the window at a moment of the server's clock.
     *
     * @param  \DateTimeImmutable  $at  The server's moment.
     */
    public function isFreshAt(\DateTimeImmutable $at): bool
    {
        $age = (float) $at->format('U.u') - $this->issuedAt;

        return $age <= self::OLDEST_SECONDS && $age >= -self::AHEAD_SECONDS;
    }

    /**
     * When the code says it was made.
     */
    public function issuedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.$this->issuedAt);
    }
}
