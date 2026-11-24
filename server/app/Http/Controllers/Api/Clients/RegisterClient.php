<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Http\Requests\Clients\RegisterClientRequest;
use App\Http\Resources\SignIn\Client;
use App\Http\Resources\SignIn\RegisteredClient;
use App\Services\SignIn\ClientService;

/**
 * Register a client (docs/design.md API-14, API-17): a frontend or an app, with its name and the exact
 * addresses it may send people back to. The answer carries the client's secret, shown this once. An address that is not registered exactly
 * is refused at sign-in.
 */
final readonly class RegisterClient
{
    /**
     * @param  ClientService  $clients  The clients.
     */
    public function __construct(private ClientService $clients) {}

    /**
     * Register it.
     *
     * @param  RegisterClientRequest  $request  The name and the return addresses.
     */
    public function __invoke(RegisterClientRequest $request): RegisteredClient
    {
        $registered = $this->clients->register($request->name(), $request->returnAddresses());

        return new RegisteredClient(Client::of($registered->client), $registered->secret);
    }
}
