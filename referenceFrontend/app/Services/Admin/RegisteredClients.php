<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Client;
use App\ApiClient\Refusal;

/**
 * The registered clients, as `listClients` answers them (docs/design.md API-14, API-17), for the keys
 * screens: the clients a key that passes on sign-ins may be made for, and the names of the clients that
 * keys already serve. Clients are few, so they are read in pages of the largest size until the API says
 * there are no more.
 */
final readonly class RegisteredClients
{
    /** The page asked for, as large as a list gives (SEC-48). */
    private const int PAGE_SIZE = 200;

    /** The most pages read. */
    private const int MOST_PAGES = 10;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * Every registered client, the newest first, as the API lists them.
     *
     * @return list<Client>|Refusal
     */
    public function all(): array|Refusal
    {
        $clients = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->api->listClients($cursor, self::PAGE_SIZE);
            if ($list instanceof Refusal) {
                return $list;
            }
            $clients = [...$clients, ...$list->items];
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $clients;
    }

    /**
     * The names of the clients keys serve, by the client's id. A client the caller may not list, or one
     * no longer registered, has no entry, and the screen shows its id.
     *
     * @param  list<?string>  $clientIds  The `clientId` of each key; null for a key that serves none.
     * @return array<string, string> Each client's name, by its id. Empty where no key serves a client,
     *                               without asking the API.
     */
    public function namesOf(array $clientIds): array
    {
        $wanted = array_filter($clientIds, static fn (?string $clientId): bool => $clientId !== null);
        if ($wanted === []) {
            return [];
        }
        $clients = $this->all();
        if ($clients instanceof Refusal) {
            return [];
        }
        $names = [];
        foreach ($clients as $client) {
            $names[$client->id] = $client->name;
        }

        return $names;
    }
}
