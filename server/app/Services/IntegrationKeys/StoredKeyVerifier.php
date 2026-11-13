<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Support\Api\VerifiedIntegrationKey;

/**
 * Checks a key sent in `MH-Integration-Key` against the stored keys (docs/design.md API-22, INT-14): the
 * API layer's caller-identifying step asks it, for a key alone and for a frontend's key beside a
 * person's token alike (API-17).
 *
 * A live key is stamped as having called, at most once a minute ({@see KeyHealth}). A value that is no
 * key, a wrong secret behind a right short id, and a key revoked or past its end are all the same
 * answer, none, which the step refuses as `noCredential` and counts as a refused credential.
 */
final readonly class StoredKeyVerifier implements IntegrationKeyVerifier
{
    /**
     * @param  IntegrationKeyService  $keys  Finds and compares the key.
     * @param  KeyHealth  $health  Stamps the call.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
    ) {}

    /**
     * The key a presented value is, when it is a live key.
     *
     * @param  string  $presentedKey  The header's value, exactly as sent.
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $presentedKey): ?VerifiedIntegrationKey
    {
        $key = $this->keys->liveKeyOf($presentedKey);
        if ($key === null) {
            return null;
        }
        $this->health->stamp($key);

        return new VerifiedIntegrationKey($key->publicId());
    }
}
