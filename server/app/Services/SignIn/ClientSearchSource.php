<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\PermissionAnswer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\SignIn\Client;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchLine;

/**
 * Registered clients, for search (docs/design.md ADM-13, API-14): found by name. A document holds the name
 * alone, never the secret or its fingerprint, of a client that has not been removed: a removed client is
 * read by no operation, so it has no document and draws no line. Only a caller who may view clients asks,
 * as their list asks, and each line is the client as its list reads it now, which works.
 */
final readonly class ClientSearchSource implements SearchSource
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller may view clients.
     * @param  ClientService  $clients  The registered clients.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private ClientService $clients,
    ) {}

    /**
     * Clients.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Clients;
    }

    /**
     * The name.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('clients', [SearchField::searchedText('name')]);
    }

    /**
     * A client.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Client)->auditRecordKind()];
    }

    /**
     * The client itself.
     *
     * @param  ChangedRecord  $record  A client.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every client registered and not removed, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function ids(?string $after, int $limit): array
    {
        return $this->clients->registeredIds($after, $limit);
    }

    /**
     * Each client's name, while it is registered.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function documents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(
            static fn (Client $client): SearchDocument => new SearchDocument($client->public_id, ['name' => $client->name]),
            $this->clients->findMany($ids),
        ));
    }

    /**
     * The name, for a caller who may view clients.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function ask(Caller $caller, string $words, int $limit, int $offset): ?SearchAsk
    {
        if (! $this->mayView($caller)) {
            return null;
        }

        return new SearchAsk($this->collection(), $words, [new SearchWeight('name')], [], $limit, $offset);
    }

    /**
     * A line for each client found that is registered, by its name as it is now, which works.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchLine>
     */
    #[\Override]
    public function lines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->mayView($caller)) {
            return [];
        }
        $clients = $this->clients->findMany(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $lines = [];
        foreach ($hits as $hit) {
            $client = $clients[$hit->id] ?? null;
            if ($client !== null) {
                $lines[] = new SearchLine($hit->id, MarkedText::marking($client->name, $hit->matched['name'] ?? []), new MarkedText('Works'));
            }
        }

        return $lines;
    }

    /**
     * Whether the caller may view clients.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayView(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::SystemClientView) === true;
    }
}
