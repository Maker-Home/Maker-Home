<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Http\Requests\Clients\ChangeClientRequest;
use App\Http\Resources\SignIn\Client;
use App\Models\SignIn\Client as ClientRecord;
use App\Services\SignIn\ClientService;

/**
 * Change a client's name or the addresses it may send people back to (docs/design.md API-14). An
 * address no longer listed is refused at sign-in from now on.
 */
final readonly class ChangeClient
{
    /**
     * @param  ClientService  $clients  The clients.
     */
    public function __construct(private ClientService $clients) {}

    /**
     * Change it.
     *
     * @param  ChangeClientRequest  $request  The name, the addresses, or both.
     * @param  ClientRecord  $clientId  The client the path named.
     */
    public function __invoke(ChangeClientRequest $request, ClientRecord $clientId): Client
    {
        return Client::of($this->clients->change($clientId, $request->name(), $request->returnAddresses()));
    }
}
