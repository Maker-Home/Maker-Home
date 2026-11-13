<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Models\SignIn\Client;

/**
 * A client just registered (docs/design.md API-14, API-17): the record and its secret, which is shown
 * this once and kept only as a hash.
 */
final readonly class RegisteredClientSecret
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
