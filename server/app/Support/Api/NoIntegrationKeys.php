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
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $presentedKey): ?VerifiedIntegrationKey
    {
        return null;
    }
}
