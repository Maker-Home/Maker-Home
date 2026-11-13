<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

/**
 * A client as registered, with its secret, shown this once and never again (docs/design.md API-14,
 * API-17).
 */
final readonly class RegisteredClient
{
    /**
     * @param  Client  $client  The client.
     * @param  string  $secret  Its secret.
     */
    public function __construct(
        public Client $client,
        #[\SensitiveParameter] public string $secret,
    ) {}
}
