<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Clients;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SignIn\Client;
use App\Http\Resources\SignIn\ClientList;
use App\Services\SignIn\ClientService;
use App\Support\Refusal;

/**
 * List the registered clients (docs/design.md API-14): the frontends and apps registered to send
 * people to the sign-in pages, the newest first.
 */
final readonly class ListClients
{
    /**
     * @param  ClientService  $clients  The clients.
     */
    public function __construct(private ClientService $clients) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ClientList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ClientList|Refusal
    {
        $page = $this->clients->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ClientList(array_map(Client::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
