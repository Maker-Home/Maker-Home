<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Http\Resources\SignIn\Client;
use App\Models\SignIn\Client as ClientRecord;

/**
 * Read one registered client (docs/design.md API-14).
 *
 * Its secret is never given: it is shown once, when the client is registered. A removed client is not
 * found, and so is the server's own client that personal tokens are issued through.
 */
final readonly class ReadClient
{
    /**
     * The client.
     *
     * @param  ClientRecord  $clientId  The client the path named.
     */
    public function __invoke(ClientRecord $clientId): Client
    {
        return Client::of($clientId);
    }
}
