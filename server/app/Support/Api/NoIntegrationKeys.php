<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\IntegrationKeyVerifier;

/**
 * The key verifier until the integration keys part binds its own: there are no keys, so none is live.
 */
final readonly class NoIntegrationKeys implements IntegrationKeyVerifier
{
    /**
     * No key is live.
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
     * No key is live.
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
