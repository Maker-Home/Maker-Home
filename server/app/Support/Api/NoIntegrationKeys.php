<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\IntegrationKeyVerifier;
use App\Support\PublicId;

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
     * There is no key to have called.
     *
     * @param  PublicId  $integrationKeyId  The key.
     * @param  int  $peopleCount  How many people.
     * @param  string  $sentTo  Where it went.
     *
     * @throws \LogicException Always: no key is ever verified here.
     */
    #[\Override]
    public function recordExport(PublicId $integrationKeyId, int $peopleCount, string $sentTo): void
    {
        throw new \LogicException('No key is ever verified before the integration keys part is bound.');
    }
}
