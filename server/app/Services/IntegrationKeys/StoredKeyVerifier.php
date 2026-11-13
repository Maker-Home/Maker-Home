<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Services\Audit\AuditPath;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\PublicId;

/**
 * Checks a key sent in `MH-Integration-Key` against the stored keys (docs/design.md API-22, INT-14): the
 * API layer's caller-identifying step asks it, for a key alone and for a frontend's key beside a
 * person's token alike (API-17).
 *
 * A live key is stamped as having called, at most once a minute ({@see KeyHealth}), and its call is
 * counted against the address it came from, which raises a security event when the key has not called
 * from there before ({@see KeyAddresses}). A value that is no
 * key, a wrong secret behind a right short id, and a key revoked or past its end are all the same
 * answer, none, which the step refuses as `noCredential` and counts as a refused credential.
 *
 * A call by a key alone that an operation reading personal data answered with people's data is written
 * on the audit path as an export, naming the key (REP-7, AUD-2): the one record that a key pulled them.
 */
final readonly class StoredKeyVerifier implements IntegrationKeyVerifier
{
    /**
     * @param  IntegrationKeyService  $keys  Finds and compares the key.
     * @param  KeyHealth  $health  Stamps the call.
     * @param  AuditPath  $audit  Records a key's export.
     * @param  KeyAddresses  $addresses  Counts the call against its address.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private AuditPath $audit,
        private KeyAddresses $addresses,
    ) {}

    /**
     * The key a presented value is, when it is a live key.
     *
     * @param  string  $presentedKey  The header's value, exactly as sent.
     * @param  string  $calledFrom  The address the call came from.
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $presentedKey, string $calledFrom): ?VerifiedIntegrationKey
    {
        $key = $this->keys->liveKeyOf($presentedKey);
        if ($key === null) {
            return null;
        }
        $this->health->stamp($key);
        $this->addresses->count($key, $calledFrom);

        return new VerifiedIntegrationKey($key->publicId());
    }

    /**
     * Record a key's export.
     *
     * @param  PublicId  $integrationKeyId  The key that called.
     * @param  int  $peopleCount  How many people the answer held.
     * @param  string  $sentTo  The address the answer went to.
     *
     * @throws \LogicException When no such key is stored.
     */
    #[\Override]
    public function recordExport(PublicId $integrationKeyId, int $peopleCount, string $sentTo): void
    {
        $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('A key that called is stored.');
        $this->audit->recordExport($key, $peopleCount, $sentTo);
    }
}
