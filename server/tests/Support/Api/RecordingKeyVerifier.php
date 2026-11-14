<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\IntegrationKeyVerifier;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\PublicId;

/**
 * A key verifier for tests whose key callers are scripted and stored nowhere: it verifies no key, and
 * keeps each export the API layer records for a key, in order.
 */
final class RecordingKeyVerifier implements IntegrationKeyVerifier
{
    /** @var list<array{keyId: string, peopleCount: int, sentTo: string}> The exports recorded. */
    public array $exports = [];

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
     * Keep the export.
     *
     * @param  PublicId  $integrationKeyId  The key.
     * @param  int  $peopleCount  How many people.
     * @param  string  $sentTo  Where it went.
     */
    #[\Override]
    public function recordExport(PublicId $integrationKeyId, int $peopleCount, string $sentTo): void
    {
        $this->exports[] = ['keyId' => $integrationKeyId->value, 'peopleCount' => $peopleCount, 'sentTo' => $sentTo];
    }
}
