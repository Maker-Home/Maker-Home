<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\VerifiedIntegrationKey;

/**
 * Checks an integration key sent in `MH-Integration-Key` (docs/design.md API-22, SEC-60).
 *
 * A key is kept only as a fingerprint, so this compares and never reads a key back. It answers for the
 * key alone: what the key may do is the permission function's question.
 */
interface IntegrationKeyVerifier
{
    /**
     * The key a presented value is, when it is a live key.
     *
     * @param  string  $presentedKey  The header's value, exactly as sent.
     * @return ?VerifiedIntegrationKey Null when the value is no key, or a revoked or ended one.
     */
    public function verify(#[\SensitiveParameter] string $presentedKey): ?VerifiedIntegrationKey;
}
