<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Models\SignIn\Client;
use App\Services\SignIn\ClientService;

/**
 * Remove a client (docs/design.md API-14): it can no longer send people to the sign-in pages, exchange
 * a code or renew a token, and no token issued to it is accepted. It asks a standing reauthentication
 * (D185), since one call could otherwise remove the client everyone signs in through.
 */
final readonly class RemoveClient
{
    /**
     * @param  ClientService  $clients  The clients.
     */
    public function __construct(private ClientService $clients) {}

    /**
     * Remove it.
     *
     * @param  Client  $clientId  The client the path named.
     */
    public function __invoke(Client $clientId): null
    {
        $this->clients->remove($clientId);

        return null;
    }
}
