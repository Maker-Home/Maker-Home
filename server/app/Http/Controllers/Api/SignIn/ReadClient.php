<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Http\Resources\SignIn\Client;
use App\Models\SignIn\Client as ClientRecord;

/**
 * Read one registered client (docs/design.md API-14).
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
