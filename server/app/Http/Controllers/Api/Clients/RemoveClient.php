<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Models\SignIn\Client;
use App\Services\SignIn\ClientService;

/**
 * Remove a client (API-14): from then on it can send nobody to the sign-in pages, exchange no code and
 * renew no token, and no token issued to it is accepted. It asks a standing reauthentication (SEC-59),
 * since one call could otherwise remove the client everyone signs in through.
 */
final readonly class RemoveClient
{
    /**
     * @param  ClientService  $clients  The clients.
     */
    public function __construct(private ClientService $clients) {}

    /** Remove it. */
    public function __invoke(Client $clientId): null
    {
        $this->clients->remove($clientId);

        return null;
    }
}
