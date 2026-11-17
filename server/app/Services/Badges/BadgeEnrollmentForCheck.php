<?php

declare(strict_types=1);

namespace App\Services\Badges;

use App\Support\Badges\BadgeCode;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * What the check of a badge's code needs of the enrollment the code names (docs/design.md ACC-5): its row
 * key, the person it is for now, its public key's bytes and whether it was revoked. It never leaves the
 * server and is never logged.
 */
final readonly class BadgeEnrollmentForCheck
{
    /**
     * @param  int  $key  The enrollment's row key.
     * @param  PublicId  $personId  The person it is for now.
     * @param  string  $publicKey  The public key's 32 bytes.
     * @param  ?CarbonImmutable  $revokedAt  When it was revoked; null while it works.
     */
    public function __construct(
        public int $key,
        public PublicId $personId,
        public string $publicKey,
        public ?CarbonImmutable $revokedAt,
    ) {}

    /**
     * The bytes of a public key as it is kept.
     *
     * @param  string  $kept  The key in base64url with no padding.
     * @return ?string Null where it is not 32 bytes.
     */
    public static function keyBytes(string $kept): ?string
    {
        $bytes = BadgeCode::decode($kept);

        return $bytes !== null && strlen($bytes) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $bytes : null;
    }
}
