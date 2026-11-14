<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\VerifiedIntegrationKey;
use App\Support\PublicId;

/**
 * Checks an integration key sent in `MH-Integration-Key` (docs/design.md API-22, SEC-60).
 *
 * A key is kept only as a fingerprint, so this compares and never reads a key back. It answers for the
 * key alone: what the key may do is the permission function's question. It also records, for the API
 * layer, what a key alone was answered with when that was people's data (REP-7, AUD-2, PRM-12).
 */
interface IntegrationKeyVerifier
{
    /**
     * The key a presented value is, when it is a live key.
     *
     * @param  string  $presentedKey  The header's value, exactly as sent.
     * @param  string  $calledFrom  The address the call came from, as the API layer read the connection
     *                              (the front's, where the front vouched for one), so a key calling from
     *                              an address it has not called from before is noticed (SEC-28).
     * @param  ?string  $userAgent  The call's `User-Agent` header, exactly as sent; null where none came.
     *                              What it states is kept as what the key's program last said of itself
     *                              (INT-14), and read by nothing that decides.
     * @return ?VerifiedIntegrationKey Null when the value is no key, or a revoked or ended one.
     */
    public function verify(#[\SensitiveParameter] string $presentedKey, string $calledFrom, ?string $userAgent): ?VerifiedIntegrationKey;

    /**
     * Record, on the audit path, that a key alone was answered with people's data: the key, how many
     * people the answer held and the address it went to; the entry names the operation and the request
     * as every entry does. The caller is inside the operation's transaction, acting as the key.
     *
     * @param  PublicId  $integrationKeyId  The key that called.
     * @param  int  $peopleCount  How many people the answer held.
     * @param  string  $sentTo  The address the answer went to: the caller's address.
     *
     * @throws \LogicException When no such key is stored.
     */
    public function recordExport(PublicId $integrationKeyId, int $peopleCount, string $sentTo): void;
}
