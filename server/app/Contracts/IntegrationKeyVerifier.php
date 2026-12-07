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
     * The key a frontend carries for a browser (docs/design.md HW-13), when it is a live key. It is
     * checked as {@see verify()} checks a key, and its call is stamped, but what its own program last said
     * of itself is left as it was: the call is the frontend's, and so is its `User-Agent`.
     *
     * @param  string  $presentedKey  The header's value, exactly as sent.
     * @param  string  $calledFrom  The address the frontend states for the browser.
     * @return ?VerifiedIntegrationKey Null when the value is no key, or a revoked or ended one.
     */
    public function verifyCarried(#[\SensitiveParameter] string $presentedKey, string $calledFrom): ?VerifiedIntegrationKey;
}
