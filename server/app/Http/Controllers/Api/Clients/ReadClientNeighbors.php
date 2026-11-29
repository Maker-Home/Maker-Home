<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\SignIn\Client;
use App\Services\SignIn\ClientService;

/**
 * Read where a registered client stands in the list of clients (docs/design.md ADM-1, API-14): the clients
 * before and after it in the list's own order, the newest first, its place and the total, so that an app's
 * page can step through the list. The list takes no filter and shows every caller who may read it every
 * registered client, so the read takes no field and is read as the list is, under its permission. A removed
 * client, and the one personal tokens are issued through, are in no list and are not found. Each neighbor is
 * named by its name, as the list's row gives it; nothing of a client's secret is in the answer. The list is
 * worked out afresh and nothing is kept.
 */
final readonly class ReadClientNeighbors
{
    /**
     * @param  ClientService  $clients  The list.
     */
    public function __construct(private ClientService $clients) {}

    /**
     * The client's place.
     *
     * @param  Client  $clientId  The client the path named.
     */
    public function __invoke(Client $clientId): ListNeighbors
    {
        $neighbors = $this->clients->neighbors($clientId);

        return ListNeighbors::of($neighbors->map(static fn (Client $client): ListNeighbor => new ListNeighbor($client->publicId(), $client->name)));
    }
}
