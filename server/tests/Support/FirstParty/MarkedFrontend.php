<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\SignIn\Client;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\FirstParty\FirstPartyCall;

/**
 * A first-party frontend as a test calls through it: its registered client, its marked key with the
 * key's text, and the origin of its return address, which it states.
 */
final readonly class MarkedFrontend
{
    /**
     * @param  Client  $client  The client its key names.
     * @param  IntegrationKey  $key  Its marked key.
     * @param  string  $keyText  The key's text.
     * @param  string  $origin  The origin of the client's return address.
     */
    public function __construct(
        public Client $client,
        public IntegrationKey $key,
        public string $keyText,
        public string $origin,
    ) {}

    /**
     * The headers of a call through this frontend: its key, the caller's address, its own address and,
     * where one is given, the browser's handle; and any header given beside, which replaces one of these.
     *
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @param  array<string, string>  $more  More headers, or replacements.
     * @return array<string, string>
     */
    public function headers(?string $handle = null, array $more = []): array
    {
        $headers = [
            KeyOnlyCallerIdentifier::KEY_HEADER => $this->keyText,
            TrustedCallerAddress::STATED_ADDRESS_HEADER => '203.0.113.40',
            FirstPartyCall::ORIGIN_HEADER => $this->origin,
        ];
        if ($handle !== null) {
            $headers[FirstPartyCall::HANDLE_HEADER] = $handle;
        }

        return [...$headers, ...$more];
    }
}
