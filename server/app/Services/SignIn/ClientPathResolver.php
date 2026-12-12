<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\PathRecordResolver;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Support\PublicId;
use App\Support\SignIn\PersonClient;

/**
 * Resolves `clientId` in a path (docs/design.md SEC-10, API-14): a registered client that has not been
 * removed. The client personal tokens are issued through, like one removed or one that never was, is
 * not found. After a person in the path it is that client as the person has it, a record of theirs
 * (API-27), so a person reaches what an app keeps about them and nobody else's.
 */
final readonly class ClientPathResolver implements PathRecordResolver
{
    /**
     * @param  ClientService  $clients  The clients.
     */
    public function __construct(private ClientService $clients) {}

    /**
     * The client an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The person, where one comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Client|PersonClient|null
    {
        $client = PublicId::fromText($value) instanceof PublicId ? $this->clients->find($value) : null;
        $person = $resolvedBefore['personId'] ?? null;

        return $client === null || ! $person instanceof Person ? $client : new PersonClient($person, $client);
    }

    /**
     * None: it reads the record before it only to join its own to it, so its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
