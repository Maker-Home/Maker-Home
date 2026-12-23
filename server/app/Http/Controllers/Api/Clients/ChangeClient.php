<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Http\Requests\Clients\ChangeClientRequest;
use App\Http\Resources\SignIn\Client;
use App\Models\SignIn\Client as ClientRecord;
use App\Services\SignIn\ClientService;

/**
 * Change a client's name or the addresses it may send people back to (API-14). An address taken off
 * the list is refused at sign-in from then on.
 */
final readonly class ChangeClient
{
    /**
     * @param  ClientService  $clients  The clients.
     */
    public function __construct(private ClientService $clients) {}

    /** Change it. */
    public function __invoke(ChangeClientRequest $request, ClientRecord $clientId): Client
    {
        return Client::of($this->clients->change($clientId, $request->name(), $request->redirectUris()));
    }
}
