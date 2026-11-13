<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\PathRecordResolver;
use App\Models\SignIn\Client;
use App\Support\PublicId;

/**
 * Resolves `clientId` in a path (docs/design.md SEC-10, API-14): a registered client that has not been
 * removed. The client personal tokens are issued through, like one removed or one that never was, is
 * not found.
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
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Client
    {
        return PublicId::fromText($value) instanceof PublicId ? $this->clients->find($value) : null;
    }
}
