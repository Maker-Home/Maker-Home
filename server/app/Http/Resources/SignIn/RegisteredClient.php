<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Support\Contract\Example;

/**
 * A client as registered, with its secret, shown this once and never again (API-14,
 * API-17).
 */
#[Example(['secret' => 'cs_3f9a1c2b7d4e5f6071829a3b4c5d6e7f'])]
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
