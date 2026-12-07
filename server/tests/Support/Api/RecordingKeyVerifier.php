<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\IntegrationKeyVerifier;
use App\Support\Api\VerifiedIntegrationKey;

/**
 * A key verifier for tests whose key callers are scripted and stored nowhere: it verifies no key.
 */
final class RecordingKeyVerifier implements IntegrationKeyVerifier
{
    /**
     * No key is verified here.
     *
     * @param  string  $presentedKey  The header's value.
     * @param  string  $calledFrom  The address the call came from.
     * @param  ?string  $userAgent  The call's `User-Agent` header.
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $presentedKey, string $calledFrom, ?string $userAgent): ?VerifiedIntegrationKey
    {
        return null;
    }

    /**
     * No key is verified here.
     *
     * @param  string  $presentedKey  The header's value.
     * @param  string  $calledFrom  The address the frontend states for the browser.
     */
    #[\Override]
    public function verifyCarried(#[\SensitiveParameter] string $presentedKey, string $calledFrom): ?VerifiedIntegrationKey
    {
        return null;
    }
}
