<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Models\SignIn\Client;
use Laravel\Passport\Bridge\ClientRepository;

/**
 * Passport's check of a client at the token address, with the client's secret compared to its
 * fingerprint and never to a slow hash (docs/design.md API-17, SEC-20): the secret is long and random and
 * made here, so a slow check would add nothing and could be used to tire the server. A client that is not
 * registered or is removed, a call that sends no secret, and a client whose kept value is not the
 * fingerprint of what was sent, one kept under the slow hash among them, are refused, and the library
 * answers `invalid_client`, which the token address counts as a refused credential
 * ({@see TokenAddressLimiter}). The third of the overrides of Passport's internals, beside the two stores.
 */
final class FingerprintClientRepository extends ClientRepository
{
    /**
     * Whether the client named is live and the secret sent is its own.
     *
     * @param  string  $clientIdentifier  The `client_id` sent.
     * @param  ?string  $clientSecret  The `client_secret` sent; null when none was.
     * @param  ?string  $grantType  The grant asked for, which changes nothing here.
     */
    #[\Override]
    public function validateClient(string $clientIdentifier, #[\SensitiveParameter] ?string $clientSecret, ?string $grantType): bool
    {
        $record = $this->clients->findActive($clientIdentifier);

        return $record instanceof Client && $clientSecret !== null && $record->secretMatches($clientSecret);
    }
}
